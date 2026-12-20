<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Exceptions\SubscriptionRequiredException;
use App\Http\Controllers\PublicJobsController;
use App\Models\CvAnalysis;
use App\Models\JobTitle;
use App\Models\User;
use App\Services\CvImprover\CvImproverApplyService;
use App\Services\CvImprover\CvImproverSuggestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class FinalCleanLaravelFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'monetization.enabled' => true,
            'monetization.free.cv_improver_free_suggestions' => 3,
            'monetization.free.daily_cv_generations' => 10,
            'monetization.free.daily_analyses' => 10,
            'openai.api_key' => '',
            'services.openai.key' => '',
        ]);
    }

    // -------------------------------------------------------------------------
    // B6: SeedAdminUser must not interpret regex backreferences in ADMIN_EMAILS
    // -------------------------------------------------------------------------

    public function test_b6_seed_admin_writes_regex_backreference_characters_literally(): void
    {
        $originalBasePath = $this->app->basePath();
        $tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sirati_b6_'.bin2hex(random_bytes(6));
        mkdir($tempDir, 0777, true);
        $envPath = $tempDir.DIRECTORY_SEPARATOR.'.env';

        try {
            $this->app->setBasePath($tempDir);

            foreach (['ops$0@example.com', 'team$1@example.com', 'ops$&@example.com', 'sec${0}@example.com'] as $email) {
                file_put_contents($envPath, "APP_NAME=Sirati\nADMIN_EMAILS=\n");

                $this->artisan('admin:seed', [
                    'email' => $email,
                    '--name' => 'Admin Test',
                    '--password' => 'strong-password-123',
                ])->assertSuccessful();

                $contents = (string) file_get_contents($envPath);
                $this->assertStringContainsString(
                    "ADMIN_EMAILS={$email}\n",
                    $contents,
                    "Expected literal email [{$email}] in ADMIN_EMAILS.",
                );
            }
        } finally {
            $this->app->setBasePath($originalBasePath);
            if (is_file($envPath)) {
                @unlink($envPath);
            }
            @rmdir($tempDir);
        }
    }

    // -------------------------------------------------------------------------
    // B10: extra_sections metrics pass AI verification on the first call
    //      (+ regression checks for B8, B9, B12)
    // -------------------------------------------------------------------------

    public function test_b10_extra_sections_metrics_verify_in_single_ai_call(): void
    {
        $user = User::factory()->create();
        $analysis = $this->makeAnalysis($user, [
            'resume_text' => "Jane Doe\njane@example.com\n\n## Summary\nPHP developer.\n\n## Experience\nEngineer - Acme\n2021 - Present\n- Built backend services\n\n## Volunteering\n- Volunteered 120 hours teaching PHP to 45 students\n\n## Awards\n- Ranked top 5% among 200 engineers\n\n## Education\nBSc CS",
        ]);

        $callCount = 0;
        $capturedPayload = null;
        $this->app->instance(CvAiProvider::class, $this->makeEchoAiProvider($callCount, $capturedPayload));

        $result = app(CvImproverApplyService::class)->apply($user, $analysis, [
            'suggestion_keys' => [],
        ]);

        $this->assertSame(1, $callCount, "Expected 1 AI call, got {$callCount}.");
        $this->assertSame('ai_verified', $result['generated_cv']->ai_output['mode'] ?? null);
        $this->assertIsArray($capturedPayload);
        $this->assertArrayHasKey('extra_sections', $capturedPayload);
        $this->assertNotEmpty($capturedPayload['extra_sections']);
    }

    public function test_b8_b9_b12_regressions_remain_intact(): void
    {
        $user = User::factory()->create();
        $analysis = $this->makeAnalysis($user, [
            'resume_text' => "Jane Doe\njane@example.com\n\n## Summary\nBackend engineer.\n\n## Skills\nPHP, Laravel\n\n## Experience\nEngineer - Acme\n- Worked on REST APIs for billing\n- Managed vendor invoice processing workflows daily\n\n## Education\nBSc CS",
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => ['Kubernetes', 'Docker', 'AWS', 'Terraform', 'Go', 'GraphQL'],
        ]);

        // B8: explicit confirmed_keywords must not pull unconfirmed missing keywords
        config(['monetization.free.cv_improver_free_suggestions' => 20]);
        $resultB8 = app(CvImproverApplyService::class)->apply($user, $analysis, [
            'suggestion_keys' => ['skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
            'gap_answers' => [
                'confirmed_keywords' => ['Docker'],
            ],
        ]);
        $markdownB8 = (string) $resultB8['generated_cv']->generated_markdown;
        $this->assertStringContainsString('Docker', $markdownB8);
        $this->assertStringNotContainsString('Kubernetes', $markdownB8);
        $this->assertStringNotContainsString('Terraform', $markdownB8);

        // B9: free user blocked from injecting linkedin via gap_answers
        config(['monetization.free.cv_improver_free_suggestions' => 3]);
        $b9Blocked = false;
        try {
            app(CvImproverApplyService::class)->apply($user, $analysis, [
                'suggestion_keys' => [],
                'confirmed_fact_keys' => [],
                'gap_answers' => ['linkedin' => 'https://linkedin.com/in/free-user'],
            ]);
        } catch (SubscriptionRequiredException|ValidationException) {
            $b9Blocked = true;
        }
        $this->assertTrue($b9Blocked);

        // B12: reusing Idempotency-Key across different analyses returns 409
        $otherAnalysis = $this->makeAnalysis($user, ['score_total' => 88, 'target_job_title' => 'Staff Engineer']);
        $makeReq = static function (User $u, string $key): Request {
            $r = Request::create('/api/cv-improver/apply', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => $key]);
            $r->setUserResolver(static fn () => $u);

            return $r;
        };

        $service = app(CvImproverApplyService::class);
        $resA = $service->apply($user, $analysis, ['suggestion_keys' => []], $makeReq($user, 'shared-idem-key'));
        $this->assertSame($analysis->id, $resA['generated_cv']->source_analysis_id);

        try {
            $service->apply($user, $otherAnalysis, ['suggestion_keys' => []], $makeReq($user, 'shared-idem-key'));
            $this->fail('Expected HttpException 409 when reusing Idempotency-Key for a different analysis.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    // -------------------------------------------------------------------------
    // C34: appendUtm preserves raw query pairs (+ C17 array query param check)
    // -------------------------------------------------------------------------

    public function test_c34_append_utm_preserves_raw_query_pairs_and_replaces_existing_utm(): void
    {
        $controller = app(PublicJobsController::class);
        $method = new ReflectionMethod($controller, 'appendUtm');

        $url = 'https://careers.example.com/apply?req.id=42&tag=a&tag=b&apply&utm_source=old&utm_medium=email&utm_campaign=old_camp&utm%5Fsource=encoded#section';
        $result = (string) $method->invoke($controller, $url, 123);

        $this->assertSame(
            'https://careers.example.com/apply?req.id=42&tag=a&tag=b&apply&utm_source=siratie&utm_medium=job_share&utm_campaign=job_123#section',
            $result,
        );

        // Valueless UTM key is also replaced, and URL without query string works cleanly
        $noQuery = (string) $method->invoke($controller, 'https://careers.example.com/job/9', 9);
        $this->assertSame(
            'https://careers.example.com/job/9?utm_source=siratie&utm_medium=job_share&utm_campaign=job_9',
            $noQuery,
        );

        $valuelessUtm = (string) $method->invoke($controller, 'https://careers.example.com/job/7?foo.bar=1&utm_source', 7);
        $this->assertSame(
            'https://careers.example.com/job/7?foo.bar=1&utm_source=siratie&utm_medium=job_share&utm_campaign=job_7',
            $valuelessUtm,
        );
    }

    public function test_c17_public_jobs_index_ignores_array_query_params(): void
    {
        $this->get('/jobs?city[]=riyadh&category[]=tech&q[]=php')
            ->assertOk();
    }

    // -------------------------------------------------------------------------
    // C41: PUT /api/auth/profile preserves job_title_id when omitted
    // -------------------------------------------------------------------------

    public function test_c41_profile_update_preserves_job_title_id_when_omitted(): void
    {
        $otherTitle = JobTitle::query()->firstOrCreate(
            ['slug' => 'other'],
            [
                'name_en' => 'Other',
                'name_ar' => 'أخرى',
                'category' => 'general',
                'is_active' => true,
            ],
        );
        $regularTitle = JobTitle::query()->firstOrCreate(
            ['slug' => 'software-engineer'],
            [
                'name_en' => 'Software Engineer',
                'name_ar' => 'مهندس برمجيات',
                'category' => 'tech',
                'is_active' => true,
            ],
        );

        $user = User::factory()->create([
            'name' => 'Ali',
            'job_title_id' => $otherTitle->id,
            'job_title_other' => 'Initial Custom Title',
        ]);
        Sanctum::actingAs($user);

        // 1. Omitting job_title_id preserves it and updates job_title_other
        $this->putJson('/api/auth/profile', [
            'name' => 'Ali',
            'job_title_other' => 'Updated Custom Title',
        ])->assertOk();

        $user->refresh();
        $this->assertSame($otherTitle->id, $user->job_title_id);
        $this->assertSame('Updated Custom Title', $user->job_title_other);

        // 2. Explicitly sending job_title_id: null clears both fields
        $this->putJson('/api/auth/profile', [
            'name' => 'Ali',
            'job_title_id' => null,
            'job_title_other' => 'Should Be Cleared',
        ])->assertOk();

        $user->refresh();
        $this->assertNull($user->job_title_id);
        $this->assertNull($user->job_title_other);

        // 3. Sending a non-"Other" job_title_id clears job_title_other
        $this->putJson('/api/auth/profile', [
            'name' => 'Ali',
            'job_title_id' => $regularTitle->id,
            'job_title_other' => 'Should Also Be Cleared',
        ])->assertOk();

        $user->refresh();
        $this->assertSame($regularTitle->id, $user->job_title_id);
        $this->assertNull($user->job_title_other);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeAnalysis(User $user, array $overrides = []): CvAnalysis
    {
        return CvAnalysis::create(array_merge([
            'user_id' => $user->id,
            'target_job_title' => 'Senior Backend Engineer',
            'resume_text' => "Jane Doe\njane@example.com\n\n## Professional Summary\nExperienced PHP engineer.\n\n## Skills\nPHP, Laravel\n\n## Experience\nSenior Engineer - Acme\n2020 - Present\n- Built APIs\n\n## Education\nBSc CS",
            'score_total' => 60,
            'grade' => 'C',
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => ['Kubernetes'],
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'quick_wins' => [],
        ], $overrides));
    }

    private function makeEchoAiProvider(int &$callCount, ?array &$capturedPayload): CvAiProvider
    {
        return new class($callCount, $capturedPayload) implements CvAiProvider
        {
            public function __construct(private int &$callCount, private ?array &$capturedPayload) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
            {
                return [];
            }

            public function generateCv(array $data): array
            {
                return [];
            }

            public function enhanceFromAnalysis(array $data): array
            {
                $this->callCount++;
                $this->capturedPayload = $data;

                return [
                    'cv_markdown' => (string) ($data['enhancement_context']['resume_text'] ?? ''),
                    'headline' => (string) ($data['target_job_title'] ?? ''),
                ];
            }

            public function enhanceCvField(string $field, string $draft, string $jobTitle, string $language): array
            {
                return [];
            }

            public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
            {
                return [];
            }

            public function classifyDocument(string $text): array
            {
                return [
                    'is_resume' => true,
                    'document_type' => 'resume',
                    'confidence' => 1.0,
                    'reason_ar' => '',
                    'reason_en' => '',
                ];
            }

            public function jobMatchAdvice(array $cvSnapshot, string $jobDescription, string $language): array
            {
                return [
                    'executive_summary' => '',
                    'strengths' => [],
                    'gaps' => [],
                    'suggestions' => [],
                ];
            }
        };
    }
}
