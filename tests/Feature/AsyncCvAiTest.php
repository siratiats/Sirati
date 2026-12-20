<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Jobs\GenerateCvAdviceJob;
use App\Jobs\GenerateCvContentJob;
use App\Jobs\RenderCvPdfJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\AiTimeouts;
use App\Services\AtsScoringService;
use App\Services\OpenAiCvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class AsyncCvAiTest extends TestCase
{
    use RefreshDatabase;

    public function test_analysis_async_header_returns_queued_and_dispatches_without_calling_ai(): void
    {
        Queue::fake();
        $provider = $this->configuredProvider();
        $provider->shouldNotReceive('analysisAdvice');

        Sanctum::actingAs(User::factory()->create());

        $response = $this->withHeader('X-Sirati-Async', '1')
            ->postJson('/api/cv-analyses', [
                'target_job_title' => 'Laravel Developer',
                'resume_text' => $this->resumeText(),
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $analysis = CvAnalysis::firstOrFail();
        $this->assertSame(AiStatus::Queued, $analysis->ai_status);
        $this->assertGreaterThan(0, $analysis->score_total);
        Queue::assertPushed(
            GenerateCvAdviceJob::class,
            fn (GenerateCvAdviceJob $job): bool => $job->analysisId === $analysis->id
                && $job->queue === config('services.cv_ai.queue', 'default'),
        );
    }

    public function test_generated_cv_async_header_returns_queued_and_dispatches_without_calling_ai(): void
    {
        Queue::fake();
        $provider = $this->configuredProvider();
        $provider->shouldNotReceive('generateCv');

        Sanctum::actingAs(User::factory()->create());

        $response = $this->withHeader('X-Sirati-Async', '1')
            ->postJson('/api/generated-cvs', $this->generationPayload());

        $response->assertCreated()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $generatedCv = GeneratedCv::firstOrFail();
        $this->assertSame(AiStatus::Queued, $generatedCv->ai_status);
        $this->assertGreaterThan(0, $generatedCv->score_total);
        $this->assertNotSame('', trim($generatedCv->generated_markdown));
        Queue::assertPushed(
            GenerateCvContentJob::class,
            fn (GenerateCvContentJob $job): bool => $job->generatedCvId === $generatedCv->id
                && $job->queue === config('services.cv_ai.queue', 'default'),
        );
    }

    public function test_analysis_to_cv_async_header_queues_generation(): void
    {
        Queue::fake();
        $provider = $this->configuredProvider();
        $provider->shouldNotReceive('generateCv');

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $analysis = $this->analysis($user);

        $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/cv-analyses/{$analysis->id}/generated-cv")
            ->assertCreated()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        Queue::assertPushedOn(config('services.cv_ai.queue', 'default'), GenerateCvContentJob::class);
    }

    public function test_update_generated_cv_async_header_returns_queued_and_dispatches(): void
    {
        Queue::fake();
        $provider = $this->configuredProvider();
        $provider->shouldNotReceive('generateCv');

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $generatedCv = $this->generatedCv($user);

        $response = $this->withHeader('X-Sirati-Async', '1')
            ->putJson("/api/generated-cvs/{$generatedCv->id}", [
                ...$this->generationPayload(),
                'summary_input' => 'Updated backend developer focused on reliable Laravel APIs.',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.ai_status', AiStatus::Queued->value);

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Queued, $generatedCv->ai_status);
        Queue::assertPushed(
            GenerateCvContentJob::class,
            fn (GenerateCvContentJob $job): bool => $job->generatedCvId === $generatedCv->id
                && $job->queue === config('services.cv_ai.queue', 'default'),
        );
    }

    public function test_analysis_job_writes_completed_feedback(): void
    {
        $user = User::factory()->create();
        $analysis = $this->analysis($user);
        $feedback = ['executive_summary' => 'Strong fit'];
        $provider = $this->configuredProvider();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andReturn($feedback);

        (new GenerateCvAdviceJob($analysis->id))
            ->handle($provider, app(AtsScoringService::class));

        $analysis->refresh();
        $this->assertSame(AiStatus::Completed, $analysis->ai_status);
        $this->assertSame($feedback, $analysis->ai_feedback);
        $this->assertNull($analysis->ai_error);
    }

    public function test_generated_cv_job_writes_completed_content_and_rescores_it(): void
    {
        $user = User::factory()->create();
        $generatedCv = $this->generatedCv($user);
        $output = [
            'cv_markdown' => "# Queue User\n\n## Skills\nLaravel, PHP, API, SQL, Git",
            'headline' => 'Laravel Developer',
        ];
        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')
            ->once()
            ->with($generatedCv->form_payload)
            ->andReturn($output);

        (new GenerateCvContentJob($generatedCv->id))
            ->handle($provider, app(AtsScoringService::class));

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);
        $this->assertSame($output, $generatedCv->ai_output);
        $this->assertSame("## Skills\nLaravel, PHP, API, SQL, Git", $generatedCv->generated_markdown);
        $this->assertNull($generatedCv->ai_error);
    }

    public function test_generated_cv_job_attributes_ai_call_log_user_without_querying_users_table(): void
    {
        Queue::fake([SendPushNotificationJob::class, RenderCvPdfJob::class]);
        config([
            'services.openai.api_key' => 'test-key',
            'services.openai.model' => 'gpt-4.1-mini',
            'services.openai.base_url' => 'https://api.openai.com/v1',
            'services.cv_ai.response_cache_enabled' => false,
        ]);

        $user = User::factory()->create();
        $generatedCv = $this->generatedCv($user);

        $queriesDuringAiPhase = [];
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => function () use (&$queriesDuringAiPhase) {
                $queriesDuringAiPhase = DB::getQueryLog();

                return Http::response([
                    'choices' => [[
                        'finish_reason' => 'stop',
                        'message' => [
                            'content' => json_encode([
                                'cv_markdown' => "# Queue User\n\n## Core Competencies\nBackend | Laravel, PHP, SQL",
                                'headline' => 'Laravel Developer',
                                'ats_notes' => ['Strong keyword coverage'],
                                'missing_information' => [],
                            ], JSON_THROW_ON_ERROR),
                        ],
                    ]],
                    'usage' => ['prompt_tokens' => 110, 'completion_tokens' => 45],
                ], 200);
            },
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            (new GenerateCvContentJob($generatedCv->id))
                ->handle(app(OpenAiCvService::class), app(AtsScoringService::class));
        } finally {
            DB::disableQueryLog();
        }

        $userSelectsBeforeAi = array_filter(
            $queriesDuringAiPhase,
            static fn (array $entry): bool => preg_match('/\bfrom\s+[`"]?users[`"]?\b/i', $entry['query']) === 1,
        );
        $this->assertCount(0, $userSelectsBeforeAi, 'GenerateCvContentJob::handle() must not lazy-load users before calling the AI provider.');

        $this->assertDatabaseHas('ai_call_logs', [
            'provider' => 'openai',
            'operation' => 'generate_cv',
            'user_id' => $user->id,
        ]);
    }

    public function test_generated_cv_job_fails_immediately_with_single_update_when_provider_unconfigured(): void
    {
        $user = User::factory()->create();
        $generatedCv = $this->generatedCv($user);

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->once()->andReturnFalse();
        $provider->shouldNotReceive('generateCv');

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            (new GenerateCvContentJob($generatedCv->id))
                ->handle($provider, app(AtsScoringService::class));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $updates = array_filter(
            $queries,
            static fn (array $entry): bool => preg_match('/^\s*update\s+[`"]?generated_cvs[`"]?\b/i', $entry['query']) === 1,
        );
        $this->assertCount(1, $updates, 'Unconfigured provider should write Failed directly without a preceding Processing update.');

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Failed, $generatedCv->ai_status);
        $this->assertSame('AI provider is not configured.', $generatedCv->ai_error);
    }

    public function test_connection_failure_is_recorded_and_rethrown_for_retry(): void
    {
        $analysis = $this->analysis(User::factory()->create());
        $provider = $this->configuredProvider();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andThrow(new ConnectionException('SMTP-style network outage'));

        try {
            (new GenerateCvAdviceJob($analysis->id))
                ->handle($provider, app(AtsScoringService::class));
            $this->fail('The transient exception should be rethrown for the queue retry.');
        } catch (ConnectionException) {
            $analysis->refresh();
            $this->assertSame(AiStatus::Processing, $analysis->ai_status);
            $this->assertNull($analysis->ai_error);
        }
    }

    public function test_refusal_is_terminal_and_does_not_throw_for_retry(): void
    {
        $analysis = $this->analysis(User::factory()->create());
        $provider = $this->configuredProvider();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andThrow(new AiRefusalException('Model declined this CV.'));

        (new GenerateCvAdviceJob($analysis->id))
            ->handle($provider, app(AtsScoringService::class));

        $analysis->refresh();
        $this->assertSame(AiStatus::Failed, $analysis->ai_status);
        $this->assertSame('Model declined this CV.', $analysis->ai_error);
    }

    public function test_truncation_is_terminal_and_does_not_throw_for_retry(): void
    {
        $generatedCv = $this->generatedCv(User::factory()->create());
        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')
            ->once()
            ->andThrow(new AiTruncationException);

        (new GenerateCvContentJob($generatedCv->id))
            ->handle($provider, app(AtsScoringService::class));

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Failed, $generatedCv->ai_status);
        $this->assertStringStartsWith(AiTruncationException::CODE, (string) $generatedCv->ai_error);
        $this->assertStringContainsString('too long', (string) $generatedCv->ai_error);
    }

    public function test_generated_cv_job_does_not_complete_without_cv_markdown(): void
    {
        $generatedCv = $this->generatedCv(User::factory()->create());
        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')
            ->once()
            ->andReturn([['full_name' => 'Queue User']]);

        try {
            (new GenerateCvContentJob($generatedCv->id))
                ->handle($provider, app(AtsScoringService::class));
            $this->fail('A reply without cv_markdown should be rethrown for the queue retry.');
        } catch (\UnexpectedValueException) {
            $generatedCv->refresh();
            $this->assertNotSame(AiStatus::Completed, $generatedCv->ai_status);
        }
    }

    public function test_permanent_job_failure_callback_marks_record_failed(): void
    {
        Queue::fake([SendPushNotificationJob::class]);

        $user = User::factory()->create();
        $generatedCv = $this->generatedCv($user);

        (new GenerateCvContentJob($generatedCv->id))
            ->failed(new RuntimeException('Worker exhausted retries.'));

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Failed, $generatedCv->ai_status);
        $this->assertSame('Worker exhausted retries.', $generatedCv->ai_error);

        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($user, $generatedCv) {
            return $job->userId === $user->id
                && $job->type === 'cv_failed'
                && $job->actionType === 'screen'
                && $job->actionUrl === 'my-cvs/'.$generatedCv->id
                // Rendered at send time in the user's notification language (#12).
                && ($job->text['title_key'] ?? null) === 'serverNotifyCvFailedTitle';
        });
    }

    public function test_cv_failure_push_carries_its_catalog_labels_whatever_the_cv_language(): void
    {
        Queue::fake([SendPushNotificationJob::class]);

        $user = User::factory()->create();
        $generatedCv = $this->generatedCv($user);
        $generatedCv->update(['language' => 'ar']);

        (new GenerateCvContentJob($generatedCv->id))
            ->failed(new RuntimeException('Worker exhausted retries across fallback providers.'));

        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($user, $generatedCv) {
            return $job->userId === $user->id
                && $job->type === 'cv_failed'
                && $job->actionType === 'screen'
                && $job->actionUrl === 'my-cvs/'.$generatedCv->id
                && ($job->text['title_key'] ?? null) === 'serverNotifyCvFailedTitle'
                && ($job->text['body_key'] ?? null) === 'serverNotifyCvFailedBody';
        });
    }

    public function test_successful_cv_generation_dispatches_ready_push_notification(): void
    {
        Queue::fake([SendPushNotificationJob::class]);

        $user = User::factory()->create();
        $generatedCv = $this->generatedCv($user);
        $generatedCv->update(['language' => 'ar']);

        $output = [
            'cv_markdown' => "# سيرة ذاتية\n\n## المهارات\nLaravel, PHP, SQL",
        ];
        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')
            ->once()
            ->andReturn($output);

        (new GenerateCvContentJob($generatedCv->id))
            ->handle($provider, app(AtsScoringService::class));

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);

        Queue::assertPushed(SendPushNotificationJob::class, function (SendPushNotificationJob $job) use ($user, $generatedCv) {
            return $job->userId === $user->id
                && $job->type === 'cv_ready'
                && $job->actionType === 'screen'
                && $job->actionUrl === 'my-cvs/'.$generatedCv->id
                && ($job->text['title_key'] ?? null) === 'serverNotifyCvReadyTitle'
                && ($job->text['body_key'] ?? null) === 'serverNotifyCvReadyBody';
        });
    }

    public function test_headerless_client_keeps_synchronous_behavior(): void
    {
        Queue::fake();
        $feedback = ['executive_summary' => 'Synchronous result'];
        $provider = $this->configuredProvider();
        $provider->shouldReceive('analysisAdvice')
            ->once()
            ->andReturn($feedback);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/cv-analyses', [
            'target_job_title' => 'Laravel Developer',
            'resume_text' => $this->resumeText(),
        ])
            ->assertCreated()
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value)
            ->assertJsonPath('data.ai_feedback.executive_summary', 'Synchronous result');

        Queue::assertNothingPushed();
    }

    public function test_headerless_generated_cv_client_keeps_synchronous_behavior(): void
    {
        Queue::fake();
        $output = [
            'cv_markdown' => "# Synchronous User\n\n## Skills\nLaravel, API, SQL",
        ];
        $provider = $this->configuredProvider();
        $provider->shouldReceive('generateCv')
            ->once()
            ->andReturn($output);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/generated-cvs', $this->generationPayload())
            ->assertCreated()
            ->assertJsonPath('data.ai_status', AiStatus::Completed->value)
            ->assertJsonPath('data.generated_markdown', $output['cv_markdown']);

        Queue::assertNotPushed(GenerateCvContentJob::class);
        Queue::assertNotPushed(GenerateCvAdviceJob::class);
        Queue::assertPushed(RenderCvPdfJob::class, fn ($job) => $job->generatedCvId === GeneratedCv::sole()->id);
        Queue::assertPushed(RenderCvPdfJob::class, 1);
        Queue::assertCount(1);
    }

    public function test_ai_jobs_have_explicit_queue_retry_and_timeout_settings(): void
    {
        $advice = new GenerateCvAdviceJob(10);
        $content = new GenerateCvContentJob(20);

        foreach ([$advice, $content] as $job) {
            $this->assertSame(config('services.cv_ai.queue', 'default'), $job->queue);
            $this->assertSame(3, $job->tries);
            $this->assertSame([10, 30], $job->backoff);
            $this->assertSame(AiTimeouts::JOB_SECONDS, $job->timeout);
        }
    }

    private function configuredProvider(): Mockery\MockInterface
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $this->app->instance(CvAiProvider::class, $provider);

        return $provider;
    }

    private function analysis(User $user): CvAnalysis
    {
        $score = app(AtsScoringService::class)->score(
            $this->resumeText(),
            'Laravel Developer',
        );

        return CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Laravel Developer',
            'input_method' => 'paste',
            'resume_text' => $this->resumeText(),
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'job_match' => $score['job_match'],
            'criteria' => $score['criteria'],
            'strengths' => $score['strengths'],
            'weaknesses' => $score['weaknesses'],
            'keywords_found' => $score['keywords_found'],
            'keywords_missing' => $score['keywords_missing'],
            'quick_wins' => $score['quick_wins'],
            'ai_status' => AiStatus::Queued,
        ]);
    }

    private function generatedCv(User $user): GeneratedCv
    {
        $payload = $this->generationPayload();
        $markdown = "# Queue User\n\n## Experience\nBuilt Laravel APIs.";
        $score = app(AtsScoringService::class)->score(
            $markdown,
            $payload['target_job_title'],
        );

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

    /**
     * @return array<string, string|null>
     */
    private function generationPayload(): array
    {
        return [
            'full_name' => 'Queue User',
            'email' => 'queue@example.com',
            'phone' => '+966500000000',
            'linkedin' => null,
            'location' => 'Riyadh',
            'target_job_title' => 'Laravel Developer',
            'job_description_input' => null,
            'language' => 'en',
            'summary_input' => 'Backend developer focused on reliable Laravel APIs.',
            'skills_input' => 'Laravel, PHP, API, SQL, Git',
            'experience_input' => 'Built and maintained Laravel APIs for multiple product teams, improving response times and reliability with measurable production outcomes.',
            'education_input' => 'Bachelor of Computer Science',
            'certifications_input' => null,
        ];
    }

    private function resumeText(): string
    {
        return <<<'CV'
Queue User
queue@example.com | +966500000000 | linkedin.com/in/queue

Summary
Laravel backend developer with 5 years of experience.

Skills
PHP, Laravel, API, SQL, Git, Agile, Backend

Experience
Backend Developer, 2021 - 2026
- Developed Laravel APIs for 40 users.
- Improved response times by 35%.

Education
Bachelor of Computer Science, 2020
CV;
    }
}
