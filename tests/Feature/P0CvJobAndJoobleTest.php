<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Jobs\RenderCvPdfJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\AtsScoringService;
use App\Services\CvTemplateRenderer;
use App\Services\Jobs\SaudiJobAggregatorService;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class P0CvJobAndJoobleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CvTemplateSeeder::class);
    }

    public function test_c25_malformed_utf8_in_ai_output_persists_valid_json_and_dispatches_pdf_job(): void
    {
        Queue::fake([RenderCvPdfJob::class, SendPushNotificationJob::class]);

        $cases = [
            'single_latin1_byte' => "hello\xB1world",
            'truncated_multibyte' => "prefix\xC3\x28suffix",
            'bom_like_invalid' => "\xFF\xFEأحمد Developer",
            'mixed_arabic_invalid' => "مهندس \x80\x81 برمجيات",
        ];

        foreach ($cases as $label => $badValue) {
            Queue::fake([RenderCvPdfJob::class, SendPushNotificationJob::class]);
            $cv = $this->makeQueuedCv();

            $output = [
                'cv_markdown' => "# Candidate Name\n\n## Skills\nLaravel, PHP, SQL, {$badValue}",
                'headline' => "Senior Engineer {$badValue}",
                'ats_notes' => ["Note {$badValue}"],
            ];

            $provider = $this->configuredProvider();
            $provider->shouldReceive('generateCv')->once()->andReturn($output);

            (new GenerateCvContentJob($cv->id))
                ->handle($provider, app(AtsScoringService::class));

            $raw = DB::table('generated_cvs')->where('id', $cv->id)->first();
            $this->assertNotNull($raw, $label);
            $this->assertSame(AiStatus::Completed->value, $raw->ai_status, $label);

            foreach (['document', 'ai_output', 'criteria'] as $column) {
                $this->assertIsString($raw->{$column}, "{$label}: {$column} must be a JSON string");
                $this->assertNotSame('0', $raw->{$column}, "{$label}: {$column} must not store json_encode(false) as '0'");
                $decoded = json_decode($raw->{$column}, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded, "{$label}: {$column} must decode to array");
            }

            $decodedOutput = json_decode($raw->ai_output, true, 512, JSON_THROW_ON_ERROR);
            $this->assertStringContainsString("\u{FFFD}", $decodedOutput['headline'], "{$label}: malformed UTF-8 must be substituted with U+FFFD");

            $fresh = $cv->fresh();
            $renderer = app(CvTemplateRenderer::class);
            $language = $fresh->language === 'en' ? 'en' : 'ar';
            $expectedFingerprint = $renderer->pdfFingerprint($fresh, $renderer->resolve(null, $language), $language);

            Queue::assertPushed(
                RenderCvPdfJob::class,
                fn (RenderCvPdfJob $job): bool => $job->generatedCvId === $fresh->id
                    && $job->fingerprint === $expectedFingerprint,
            );
            Queue::assertPushed(RenderCvPdfJob::class, 1);
        }
    }

    public function test_c25_completion_with_matching_expected_updated_at_dispatches_render_pdf_job(): void
    {
        Queue::fake([RenderCvPdfJob::class, SendPushNotificationJob::class]);

        $cv = $this->makeQueuedCv();
        $expectedUpdatedAt = $cv->updated_at->toISOString();

        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')->once()->andReturn([
            'cv_markdown' => "# Candidate Name\n\n## Skills\nLaravel, PHP, API, SQL, Git",
            'headline' => 'Laravel Developer',
        ]);

        (new GenerateCvContentJob($cv->id, $expectedUpdatedAt))
            ->handle($provider, app(AtsScoringService::class));

        $fresh = $cv->fresh();
        $this->assertSame(AiStatus::Completed, $fresh->ai_status);

        $renderer = app(CvTemplateRenderer::class);
        $expectedFingerprint = $renderer->pdfFingerprint($fresh, $renderer->resolve(null, 'en'), 'en');

        Queue::assertPushed(
            RenderCvPdfJob::class,
            fn (RenderCvPdfJob $job): bool => $job->generatedCvId === $fresh->id
                && $job->fingerprint === $expectedFingerprint,
        );
        Queue::assertPushed(RenderCvPdfJob::class, 1);
        Queue::assertPushed(SendPushNotificationJob::class, 1);
    }

    public function test_c25_superseded_mid_flight_completion_discards_output_and_skips_pdf_dispatch(): void
    {
        Queue::fake([RenderCvPdfJob::class, SendPushNotificationJob::class]);

        $cv = $this->makeQueuedCv();
        $originalUpdatedAt = $cv->updated_at->toISOString();

        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')->once()->andReturnUsing(function () use ($cv): array {
            DB::table('generated_cvs')
                ->where('id', $cv->id)
                ->update(['updated_at' => $cv->updated_at->copy()->addSeconds(15)]);

            return [
                'cv_markdown' => "# Stale Output\n\n## Skills\nObsolete",
                'headline' => 'Stale Headline',
            ];
        });

        (new GenerateCvContentJob($cv->id, $originalUpdatedAt))
            ->handle($provider, app(AtsScoringService::class));

        $fresh = $cv->fresh();
        $this->assertSame(AiStatus::Processing, $fresh->ai_status);
        $this->assertStringNotContainsString('Stale Output', (string) $fresh->generated_markdown);

        Queue::assertNotPushed(RenderCvPdfJob::class);
        Queue::assertNotPushed(SendPushNotificationJob::class);
    }

    public function test_b4_jooble_exception_redacts_raw_and_url_encoded_api_key_everywhere(): void
    {
        $apiKeys = [
            'raw' => 'jooble-secret-key-998877',
            'special_chars' => 'jb+key/with spaces=and%20tok',
        ];

        foreach ($apiKeys as $label => $apiKey) {
            Cache::flush();
            Log::spy();
            config(['services.jooble.api_key' => $apiKey]);

            $rawEncoded = rawurlencode($apiKey);
            $plusEncoded = urlencode($apiKey);
            $lowerHexEncoded = strtolower($rawEncoded);

            $errorMessage = sprintf(
                'cURL error 28: Operation timed out for https://jooble.org/api/%s?r=%s&u=%s&l=%s',
                $apiKey,
                $rawEncoded,
                $plusEncoded,
                $lowerHexEncoded,
            );

            Http::swap(new HttpFactory);
            Http::fake([
                'https://jooble.org/api/*' => fn () => throw new ConnectionException($errorMessage),
            ]);

            $service = app(SaudiJobAggregatorService::class);
            $feed = [
                'source' => 'jooble_sa',
                'name' => 'Jooble Saudi Arabia',
                'type' => 'jooble_api',
                'language' => 'en',
            ];

            // Direct call throws sanitized RuntimeException without previous exception chain.
            try {
                $service->aggregateJoobleApi($feed);
                $this->fail("{$label}: expected RuntimeException to be thrown");
            } catch (RuntimeException $e) {
                $this->assertNull($e->getPrevious(), "{$label}: previous exception chain must not retain secret");
                $this->assertStringContainsString('[REDACTED]', $e->getMessage(), $label);
                foreach (array_unique([$apiKey, $rawEncoded, $plusEncoded, $lowerHexEncoded]) as $variant) {
                    $this->assertStringNotContainsStringIgnoringCase($variant, $e->getMessage(), "{$label}: direct exception leaked {$variant}");
                }
            }

            // AggregateAll path redacts in returned errors, last_error cache, and logs.
            $result = $service->aggregateAll([$feed]);
            $this->assertCount(1, $result['errors'], $label);
            $cachedError = (string) Cache::get('job_feed:jooble_sa:last_error', '');

            $this->assertStringContainsString('[REDACTED]', $result['errors'][0], $label);
            $this->assertStringContainsString('[REDACTED]', $cachedError, $label);

            foreach (array_unique([$apiKey, $rawEncoded, $plusEncoded, $lowerHexEncoded]) as $variant) {
                $this->assertStringNotContainsStringIgnoringCase($variant, $result['errors'][0], "{$label}: errors[] leaked {$variant}");
                $this->assertStringNotContainsStringIgnoringCase($variant, $cachedError, "{$label}: last_error leaked {$variant}");
            }

            Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context = []) use ($apiKey, $rawEncoded, $plusEncoded, $lowerHexEncoded): bool {
                $haystack = $message.' '.json_encode($context);
                foreach (array_unique([$apiKey, $rawEncoded, $plusEncoded, $lowerHexEncoded]) as $variant) {
                    if (stripos($haystack, $variant) !== false) {
                        return false;
                    }
                }

                return true;
            })->atLeast()->once();
        }
    }

    public function test_b4_record_feed_success_clears_stale_errors_and_warnings(): void
    {
        Cache::flush();
        $service = app(SaudiJobAggregatorService::class);
        $source = 'telegram_jobmag';

        $service->recordFeedFailure($source, 'Temporary HTTP 503');
        $service->recordFeedWarning($source, 'Empty body on previous run');

        $this->assertNotNull(Cache::get("job_feed:{$source}:last_error"));
        $this->assertNotNull(Cache::get("job_feed:{$source}:last_failure_at"));
        $this->assertNotNull(Cache::get("job_feed:{$source}:last_warning"));
        $this->assertNotNull(Cache::get("job_feed:{$source}:last_warning_at"));

        $service->recordFeedSuccess($source, 14);

        $this->assertNull(Cache::get("job_feed:{$source}:last_error"));
        $this->assertNull(Cache::get("job_feed:{$source}:last_failure_at"));
        $this->assertNull(Cache::get("job_feed:{$source}:last_warning"));
        $this->assertNull(Cache::get("job_feed:{$source}:last_warning_at"));
        $this->assertNull(Cache::get("job_feed:{$source}:consecutive_failures"));
        $this->assertNull(Cache::get("job_feed:{$source}:consecutive_zero_fetches"));
        $this->assertSame(14, Cache::get("job_feed:{$source}:last_fetched_count"));
        $this->assertNotNull(Cache::get("job_feed:{$source}:last_success_at"));

        $health = collect($service->getFeedsHealth())->keyBy('source')->get($source);
        $this->assertNotNull($health);
        $this->assertTrue($health['healthy']);
        $this->assertNull($health['last_issue']);
    }

    private function makeQueuedCv(): GeneratedCv
    {
        $user = User::factory()->create();
        $payload = [
            'full_name' => 'Candidate Name',
            'email' => 'candidate@example.com',
            'phone' => '+966500000001',
            'linkedin' => null,
            'location' => 'Riyadh',
            'target_job_title' => 'Laravel Developer',
            'job_description_input' => null,
            'language' => 'en',
            'summary_input' => 'Backend engineer building resilient Laravel APIs.',
            'skills_input' => 'Laravel, PHP, API, SQL, Git',
            'experience_input' => 'Built scalable APIs and backend services for enterprise systems.',
            'education_input' => 'BSc Computer Science',
            'certifications_input' => null,
        ];
        $markdown = "# Candidate Name\n\n## Experience\nBuilt Laravel APIs.";
        $score = app(AtsScoringService::class)->score($markdown, $payload['target_job_title']);

        return GeneratedCv::create([
            ...$payload,
            'user_id' => $user->id,
            'generated_markdown' => $markdown,
            'form_payload' => $payload,
            'ai_status' => AiStatus::Queued,
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'criteria' => $score['criteria'],
        ]);
    }

    private function configuredProvider(): CvAiProvider
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturn(true);

        return $provider;
    }
}
