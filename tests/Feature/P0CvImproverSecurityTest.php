<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Models\CvAnalysis;
use App\Models\CvTemplate;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\CvImprover\CvImproverApplyService;
use App\Services\CvImprover\CvImproverSuggestionService;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class P0CvImproverSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CvTemplateSeeder::class);

        config([
            'monetization.enabled' => true,
            'monetization.free.cv_improver_free_suggestions' => 3,
            'monetization.free.daily_cv_generations' => 5,
            'monetization.free.daily_analyses' => 10,
        ]);

        // Ensure AI is disabled by default so deterministic paths run predictably.
        $this->app->instance(CvAiProvider::class, $this->makeFakeAiProvider(false));
    }

    public function test_b8_partial_confirmed_keywords_never_injects_unconfirmed_missing_skills(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($user);

        $missing = ['Kubernetes', 'Docker', 'AWS', 'Terraform', 'Go', 'GraphQL'];
        $analysis = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => $missing,
        ]);

        $response = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => ['skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
            'gap_answers' => [
                'confirmed_keywords' => ['Docker'],
            ],
        ])->assertStatus(201);

        $skillsInput = (string) $response->json('data.generated_cv.skills_input');
        $parsedSkills = array_map('trim', explode(',', $skillsInput));

        $this->assertContains('Docker', $parsedSkills);
        foreach (['Kubernetes', 'AWS', 'Terraform', 'Go', 'GraphQL'] as $unconfirmed) {
            $this->assertNotContains($unconfirmed, $parsedSkills, "Unconfirmed skill {$unconfirmed} must not be injected.");
        }
    }

    public function test_b8_empty_confirmed_keywords_injects_zero_missing_skills(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($user);

        $missing = ['Kubernetes', 'Docker', 'AWS', 'Terraform', 'Go', 'GraphQL'];
        $analysis = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => $missing,
        ]);

        $response = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => ['skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
            'gap_answers' => [
                'confirmed_keywords' => [],
            ],
        ])->assertStatus(201);

        $skillsInput = (string) $response->json('data.generated_cv.skills_input');
        $parsedSkills = array_map('trim', explode(',', $skillsInput));

        foreach ($missing as $unconfirmed) {
            $this->assertNotContains($unconfirmed, $parsedSkills, "Unconfirmed skill {$unconfirmed} must not be injected on empty confirmation.");
        }
    }

    public function test_b8_transferable_skills_only_suppresses_unconfirmed_missing_skills_injection(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($user);

        $missing = ['Kubernetes', 'Terraform', 'Helm', 'Istio'];
        $analysis = $this->createAnalysis($user, $this->resumeWithSkills('PHP, SQL'), [
            'keywords_found' => ['PHP', 'SQL'],
            'keywords_missing' => $missing,
        ]);

        $response = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => ['skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
            'gap_answers' => [
                'transferable_skills' => ['CI/CD'],
            ],
        ])->assertStatus(201);

        $parsedSkills = array_map('trim', explode(',', (string) $response->json('data.generated_cv.skills_input')));
        $this->assertContains('CI/CD', $parsedSkills);
        foreach ($missing as $unconfirmed) {
            $this->assertNotContains($unconfirmed, $parsedSkills);
        }
    }

    public function test_b8_direct_top_level_confirmed_keywords_override_skips_missing_keywords_injection(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        $missing = ['Kubernetes', 'AWS', 'Terraform'];
        $analysis = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => $missing,
        ]);

        $result = app(CvImproverApplyService::class)->apply($user, $analysis, [
            'suggestion_keys' => ['skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
            'confirmed_keywords' => [],
        ]);

        $parsedSkills = array_map('trim', explode(',', (string) $result['generated_cv']->skills_input));
        foreach ($missing as $unconfirmed) {
            $this->assertNotContains($unconfirmed, $parsedSkills);
        }
    }

    public function test_b8_legacy_omitted_skill_confirmation_still_appends_missing_keywords(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($user);

        $missing = ['Docker', 'Redis'];
        $analysis = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => $missing,
        ]);

        $response = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => ['skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
        ])->assertStatus(201);

        $parsedSkills = array_map('trim', explode(',', (string) $response->json('data.generated_cv.skills_input')));
        foreach ($missing as $keyword) {
            $this->assertContains($keyword, $parsedSkills);
        }
    }

    public function test_b9_linkedin_fails_closed_when_catalog_drops_contact_add_linkedin_and_cv_lacks_linkedin(): void
    {
        $freeUser = User::factory()->create(['is_premium' => false]);
        $premiumUser = User::factory()->create(['premium_until' => now()->addMonth()]);

        // Craft a CV with no LinkedIn and enough higher-priority gaps (career pivot + missing keywords +
        // 2 unquantified bullets + missing dates) so MAX_GAPS=5 drops contact_linkedin from the catalog.
        $analysisFree = $this->createAnalysis($freeUser, $this->resumeDroppingLinkedinGap(), [
            'target_job_title' => 'Registered Nurse',
            'keywords_found' => ['PHP'],
            'keywords_missing' => ['Triage', 'BLS', 'EMR', 'HIPAA', 'Patient Care', 'Vital Signs'],
        ]);

        $catalogFree = app(CvImproverSuggestionService::class)->resolveSuggestionsForApply($analysisFree, $freeUser, 'en');
        $this->assertArrayNotHasKey(
            'contact_add_linkedin',
            $catalogFree,
            'Precondition: MAX_GAPS=5 should drop contact_add_linkedin for this CV.',
        );

        // Free user: both top-level linkedin and gap_answers.linkedin must return 402.
        Sanctum::actingAs($freeUser);
        $this->postJson("/api/cv-improver/sessions/{$analysisFree->id}/apply", [
            'suggestion_keys' => [],
            'linkedin' => 'https://linkedin.com/in/attacker-top',
        ])
            ->assertStatus(402)
            ->assertJsonPath('feature', 'cv_improver_suggestions');

        $this->postJson("/api/cv-improver/sessions/{$analysisFree->id}/apply", [
            'suggestion_keys' => [],
            'gap_answers' => ['linkedin' => 'https://linkedin.com/in/attacker-gap'],
        ])
            ->assertStatus(402)
            ->assertJsonPath('feature', 'cv_improver_suggestions');

        // Premium user: both top-level linkedin and gap_answers.linkedin must fail closed with 422.
        $analysisPro = $this->createAnalysis($premiumUser, $this->resumeDroppingLinkedinGap(), [
            'target_job_title' => 'Registered Nurse',
            'keywords_found' => ['PHP'],
            'keywords_missing' => ['Triage', 'BLS', 'EMR', 'HIPAA', 'Patient Care', 'Vital Signs'],
        ]);
        $catalogPro = app(CvImproverSuggestionService::class)->resolveSuggestionsForApply($analysisPro, $premiumUser, 'en');
        $this->assertArrayNotHasKey('contact_add_linkedin', $catalogPro);

        Sanctum::actingAs($premiumUser);
        $this->postJson("/api/cv-improver/sessions/{$analysisPro->id}/apply", [
            'suggestion_keys' => [],
            'linkedin' => 'https://linkedin.com/in/pro-top',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'FACT_CONFIRMATION_REQUIRED');

        $this->postJson("/api/cv-improver/sessions/{$analysisPro->id}/apply", [
            'suggestion_keys' => [],
            'gap_answers' => ['linkedin' => 'https://linkedin.com/in/pro-gap'],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'FACT_CONFIRMATION_REQUIRED');
    }

    public function test_b9_top_level_linkedin_is_gated_when_catalog_includes_contact_add_linkedin(): void
    {
        config(['monetization.free.cv_improver_free_suggestions' => 1]);
        $freeUser = User::factory()->create(['is_premium' => false]);
        $premiumUser = User::factory()->create(['premium_until' => now()->addMonth()]);

        $cvWithoutLinkedin = <<<'CV'
Salem Sayer
Backend Developer
salem@example.com | +966 50 123 4567

## Summary
Backend developer delivering scalable PHP and Laravel APIs for enterprise operations.

## Skills
PHP, Laravel, SQL

## Experience
Backend Developer, Acme Labs (2020 - 2024)
- Reduced API latency by 35% across 4 core services serving 10000 users.
- Automated deployment pipelines cutting release duration by 50% for 3 squads.
- Improved test coverage from 40% to 88% across 12 backend modules.

## Education
B.Sc. Computer Science, King Saud University
CV;

        $analysisFree = $this->createAnalysis($freeUser, $cvWithoutLinkedin, [
            'keywords_found' => ['PHP', 'Laravel', 'SQL'],
            'keywords_missing' => [],
        ]);
        $catalogFree = app(CvImproverSuggestionService::class)->resolveSuggestionsForApply($analysisFree, $freeUser, 'en');
        $this->assertArrayHasKey('contact_add_linkedin', $catalogFree);
        $this->assertTrue($catalogFree['contact_add_linkedin']['locked']);

        Sanctum::actingAs($freeUser);
        $this->postJson("/api/cv-improver/sessions/{$analysisFree->id}/apply", [
            'suggestion_keys' => [],
            'linkedin' => 'https://linkedin.com/in/free-bypass',
        ])
            ->assertStatus(402)
            ->assertJsonPath('feature', 'cv_improver_suggestions');

        $analysisPro = $this->createAnalysis($premiumUser, $cvWithoutLinkedin, [
            'keywords_found' => ['PHP', 'Laravel', 'SQL'],
            'keywords_missing' => [],
        ]);
        Sanctum::actingAs($premiumUser);

        // Unconfirmed top-level linkedin -> 422.
        $this->postJson("/api/cv-improver/sessions/{$analysisPro->id}/apply", [
            'suggestion_keys' => [],
            'linkedin' => 'https://linkedin.com/in/pro-unconfirmed',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'FACT_CONFIRMATION_REQUIRED');

        // Confirmed contact_add_linkedin -> 201 and writes linkedin.
        $this->postJson("/api/cv-improver/sessions/{$analysisPro->id}/apply", [
            'suggestion_keys' => ['contact_add_linkedin'],
            'confirmed_fact_keys' => ['contact_add_linkedin'],
            'linkedin' => 'https://linkedin.com/in/pro-confirmed',
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.generated_cv.linkedin', 'https://linkedin.com/in/pro-confirmed');
    }

    public function test_b9_existing_cv_linkedin_is_allowed_without_402_or_422(): void
    {
        $freeUser = User::factory()->create(['is_premium' => false]);
        Sanctum::actingAs($freeUser);

        $cvWithLinkedin = <<<'CV'
Salem Sayer
Backend Developer
salem@example.com | +966 50 123 4567 | https://linkedin.com/in/existing-owner

## Summary
Backend developer delivering scalable PHP and Laravel APIs for enterprise operations.

## Skills
PHP, Laravel, SQL

## Experience
Backend Developer, Acme Labs (2020 - 2024)
- Reduced API latency by 35% across 4 core services serving 10000 users.
- Automated deployment pipelines cutting release duration by 50% for 3 squads.
- Improved test coverage from 40% to 88% across 12 backend modules.

## Education
B.Sc. Computer Science, King Saud University
CV;

        $analysis = $this->createAnalysis($freeUser, $cvWithLinkedin, [
            'keywords_found' => ['PHP', 'Laravel', 'SQL'],
            'keywords_missing' => [],
        ]);

        $response = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => [],
            'linkedin' => 'https://linkedin.com/in/existing-owner',
        ])->assertStatus(201);

        $this->assertSame('https://linkedin.com/in/existing-owner', $response->json('data.generated_cv.linkedin'));
    }

    public function test_b12_idempotency_key_cross_analysis_reuse_returns_409(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($user);

        $analysisA = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'score_total' => 55,
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => ['Docker'],
        ]);
        $analysisB = $this->createAnalysis($user, $this->resumeWithSkills('Python, Django'), [
            'score_total' => 82,
            'keywords_found' => ['Python', 'Django'],
            'keywords_missing' => ['FastAPI'],
        ]);

        $headers = ['Idempotency-Key' => 'cross-analysis-key-001'];

        $this->postJson("/api/cv-improver/sessions/{$analysisA->id}/apply", [
            'suggestion_keys' => ['summary_strengthen'],
        ], $headers)->assertStatus(201);

        // Reusing the same key against a different analysis must abort 409.
        $this->postJson("/api/cv-improver/sessions/{$analysisB->id}/apply", [
            'suggestion_keys' => [],
        ], $headers)->assertStatus(409);

        $this->assertSame(1, GeneratedCv::where('user_id', $user->id)->count());

        // Reusing a key belonging to a GeneratedCv with null source_analysis_id must also abort 409.
        GeneratedCv::query()->create([
            'user_id' => $user->id,
            'source_analysis_id' => null,
            'idempotency_key' => 'orphan-gen-cv-key-001',
            'full_name' => 'Test User',
            'target_job_title' => 'Engineer',
            'language' => 'en',
            'skills_input' => 'PHP',
            'experience_input' => 'Dev',
            'education_input' => 'BSc',
            'generated_markdown' => '## Summary\nTest',
            'form_payload' => [],
            'ai_status' => AiStatus::Completed,
            'score_total' => 70,
            'grade' => 'B',
        ]);

        $this->postJson("/api/cv-improver/sessions/{$analysisA->id}/apply", [
            'suggestion_keys' => [],
        ], ['Idempotency-Key' => 'orphan-gen-cv-key-001'])->assertStatus(409);
    }

    public function test_b12_fast_path_replay_returns_stored_audit_and_template_not_caller_args(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($user);

        CvTemplate::query()->updateOrCreate(
            ['slug' => 'secondary-modern'],
            [
                'name_ar' => 'حديث',
                'name_en' => 'Secondary Modern',
                'renderer_key' => 'classic_rtl',
                'language_direction' => 'both',
                'supported_languages' => ['ar', 'en'],
                'supported_sections' => ['summary', 'skills', 'experience', 'education'],
                'color_tokens' => ['primary' => '#112233', 'accent' => '#112233'],
                'config_json' => [],
                'is_active' => true,
                'is_default' => false,
                'sort_order' => 2,
            ],
        );

        $analysis = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => ['Docker'],
        ]);

        $headers = ['Idempotency-Key' => 'replay-template-null-001'];
        $first = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => ['summary_strengthen', 'skills_add_missing'],
            'confirmed_fact_keys' => ['skills_add_missing'],
            'template' => null,
        ], $headers)->assertStatus(201);

        $replay = $this->postJson("/api/cv-improver/sessions/{$analysis->id}/apply", [
            'suggestion_keys' => [],
            'confirmed_fact_keys' => [],
            'template' => 'secondary-modern',
        ], $headers)->assertStatus(200);

        $this->assertSame($first->json('data.generated_cv.id'), $replay->json('data.generated_cv.id'));
        $this->assertSame(['summary_strengthen', 'skills_add_missing'], $replay->json('data.applied_suggestion_keys'));
        $this->assertSame(['skills_add_missing'], $replay->json('data.confirmed_fact_keys'));
        $this->assertNull($replay->json('data.template'));
    }

    public function test_b12_transactional_replay_returns_stored_audit_and_template_and_rejects_cross_analysis(): void
    {
        $user = User::factory()->create(['premium_until' => now()->addMonth()]);

        $analysisA = $this->createAnalysis($user, $this->resumeWithSkills('PHP, Laravel'), [
            'score_total' => 50,
            'keywords_found' => ['PHP', 'Laravel'],
            'keywords_missing' => ['Docker'],
        ]);
        $analysisB = $this->createAnalysis($user, $this->resumeWithSkills('Go, gRPC'), [
            'score_total' => 75,
            'keywords_found' => ['Go', 'gRPC'],
            'keywords_missing' => ['Kubernetes'],
        ]);

        $key = 'tx-race-key-001';
        // Simulate a concurrent winner inserting the row right after the fast path passes
        // and before DB::transaction acquires the per-user lock.
        $this->app->instance(CvAiProvider::class, $this->makeFakeAiProvider(true, function () use ($user, $analysisA, $key): void {
            if (! GeneratedCv::where('user_id', $user->id)->where('idempotency_key', $key)->exists()) {
                GeneratedCv::query()->create([
                    'user_id' => $user->id,
                    'source_analysis_id' => $analysisA->id,
                    'idempotency_key' => $key,
                    'full_name' => 'Winner Name',
                    'target_job_title' => 'Laravel Developer',
                    'language' => 'en',
                    'skills_input' => 'PHP',
                    'experience_input' => 'Dev',
                    'education_input' => 'BSc',
                    'generated_markdown' => '## Summary\nWinner',
                    'form_payload' => [
                        'template' => 'ats-classic-professional',
                        'cv_improver_audit' => [
                            'analysis_id' => $analysisA->id,
                            'applied_suggestion_keys' => ['summary_strengthen', 'skills_add_missing'],
                            'confirmed_fact_keys' => ['skills_add_missing'],
                        ],
                    ],
                    'ai_status' => AiStatus::Completed,
                    'score_total' => 88,
                    'grade' => 'A',
                ]);
            }
        }));

        $requestSame = Request::create("/api/cv-improver/sessions/{$analysisA->id}/apply", 'POST');
        $requestSame->headers->set('Idempotency-Key', $key);
        $requestSame->setUserResolver(static fn () => $user);

        $replayed = app(CvImproverApplyService::class)->apply($user, $analysisA, [
            'suggestion_keys' => [],
            'confirmed_fact_keys' => [],
            'template' => 'caller-override-template',
        ], $requestSame);

        $this->assertTrue($replayed['replayed']);
        $this->assertSame(['summary_strengthen', 'skills_add_missing'], $replayed['applied_suggestion_keys']);
        $this->assertSame(['skills_add_missing'], $replayed['confirmed_fact_keys']);
        $this->assertSame('ats-classic-professional', $replayed['template']);
        $this->assertSame(50, $replayed['score_before']);
        $this->assertSame(88, $replayed['score_after']);
        $this->assertSame(38, $replayed['score_delta']);

        // Now test transactional cross-analysis race: row does not exist yet on fast path,
        // winner inserts for analysisA while request is for analysisB -> must throw 409.
        $keyCross = 'tx-race-cross-001';
        $this->app->instance(CvAiProvider::class, $this->makeFakeAiProvider(true, function () use ($user, $analysisA, $keyCross): void {
            if (! GeneratedCv::where('user_id', $user->id)->where('idempotency_key', $keyCross)->exists()) {
                GeneratedCv::query()->create([
                    'user_id' => $user->id,
                    'source_analysis_id' => $analysisA->id,
                    'idempotency_key' => $keyCross,
                    'full_name' => 'Winner A',
                    'target_job_title' => 'Laravel Developer',
                    'language' => 'en',
                    'skills_input' => 'PHP',
                    'experience_input' => 'Dev',
                    'education_input' => 'BSc',
                    'generated_markdown' => '## Summary\nWinner A',
                    'form_payload' => [],
                    'ai_status' => AiStatus::Completed,
                    'score_total' => 90,
                    'grade' => 'A',
                ]);
            }
        }));

        $requestCross = Request::create("/api/cv-improver/sessions/{$analysisB->id}/apply", 'POST');
        $requestCross->headers->set('Idempotency-Key', $keyCross);
        $requestCross->setUserResolver(static fn () => $user);

        try {
            app(CvImproverApplyService::class)->apply($user, $analysisB, [
                'suggestion_keys' => [],
            ], $requestCross);
            $this->fail('Expected HTTP 409 on transactional cross-analysis Idempotency-Key collision.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createAnalysis(User $user, string $resumeText, array $overrides = []): CvAnalysis
    {
        return CvAnalysis::query()->create([
            'user_id' => $user->id,
            'target_job_title' => 'Laravel Backend Developer',
            'resume_text' => $resumeText,
            'file_hash' => hash('sha256', $resumeText.uniqid('', true)),
            'score_total' => 60,
            'grade' => 'C',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
            ...$overrides,
        ]);
    }

    private function resumeWithSkills(string $skills): string
    {
        return <<<CV
Salem Sayer
Laravel Backend Developer
salem@example.com | +966 59 189 0300

## Summary
Responsible for building backend services and APIs for business teams.

## Skills
{$skills}

## Experience
Backend Developer, Sirati Labs (2021 - 2024)
- Responsible for developing backend endpoints for internal portals.
- Worked on database queries and reporting pages for operations teams.

## Education
Bachelor of Computer Science, King Saud University
CV;
    }

    private function resumeDroppingLinkedinGap(): string
    {
        return <<<'CV'
Salem Sayer
Senior Software Engineer
salem@example.com | +966 50 123 4567

## Summary
Short software summary.

## Skills
PHP, Laravel, SQL, Docker, Redis, Kubernetes

## Experience
Software Engineer, Tech Corp
- Responsible for developing backend endpoints and internal web dashboards for teams.
- Worked on database migrations and reporting workflows across operations units.
- Helped with release checklists and documentation updates across internal services.

## Education
B.Sc. Computer Science, King Saud University
CV;
    }

    private function makeFakeAiProvider(bool $configured, ?callable $onEnhance = null): CvAiProvider
    {
        return new class($configured, $onEnhance) implements CvAiProvider
        {
            /** @var callable|null */
            private $onEnhance;

            public function __construct(
                private readonly bool $configured,
                ?callable $onEnhance,
            ) {
                $this->onEnhance = $onEnhance;
            }

            public function isConfigured(): bool
            {
                return $this->configured;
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
                if ($this->onEnhance !== null) {
                    ($this->onEnhance)($data);
                }

                return ['cv_markdown' => ''];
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
