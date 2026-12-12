<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Exceptions\AiTruncationException;
use App\Jobs\GenerateCvContentJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\Ai\PostGenerationInvariantChecker;
use App\Services\Ai\Prompts\EnhanceFromAnalysisPrompt;
use App\Services\Ai\Schemas\EnhanceFromAnalysisSchema;
use App\Services\Ai\Schemas\OperationSchemas;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use App\Services\ClaudeCvService;
use App\Services\OpenAiCvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class EnhanceFromAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.cv_ai.response_cache_enabled' => false,
            'services.openai.api_key' => '',
            'services.openai.model' => 'gpt-4.1-mini',
            'services.openai.base_url' => 'https://api.openai.com/v1',
            'services.anthropic.api_key' => '',
            'services.anthropic.model' => 'claude-haiku-4-5',
            'services.anthropic.base_url' => 'https://api.anthropic.com/v1',
            'gemini.api_key' => '',
        ]);
    }

    public function test_schema_and_prompt_version_invariants(): void
    {
        $this->assertSame(8192, EnhanceFromAnalysisSchema::MAX_TOKENS);
        $this->assertSame(8192, OperationSchemas::maxTokens(EnhanceFromAnalysisSchema::NAME));
        $this->assertGreaterThanOrEqual(17, (int) CachedCvAiProvider::PROMPT_VERSION);

        $format = OperationSchemas::responseFormat(EnhanceFromAnalysisSchema::NAME);
        $this->assertTrue($format['json_schema']['strict']);
        $this->assertFalse($format['json_schema']['schema']['additionalProperties']);
        $this->assertSame(
            ['cv_markdown', 'headline', 'ats_notes', 'missing_information', 'preserved_facts', 'added_facts'],
            $format['json_schema']['schema']['required'],
        );

        $system = EnhanceFromAnalysisPrompt::systemPrompt();
        $this->assertStringContainsString('NEVER drop existing factual metrics', $system);
        $this->assertStringContainsString('5-7 punchy', $system);

        $retryPrompt = EnhanceFromAnalysisPrompt::userPrompt([
            'language' => 'en',
            '_invariant_corrections' => ['Source CV metric: 35%', 'Confirmed keyword: Kubernetes'],
        ]);
        $this->assertStringContainsString('CRITICAL CORRECTION REQUIRED', $retryPrompt);
        $this->assertStringContainsString('Source CV metric: 35%', $retryPrompt);
        $this->assertStringContainsString('Confirmed keyword: Kubernetes', $retryPrompt);
        $this->assertStringNotContainsString('_invariant_corrections', $retryPrompt);

        // Bridging mode is active ONLY when career_pivot.is_pivot === true.
        $nonPivotPrompt = EnhanceFromAnalysisPrompt::userPrompt([
            'language' => 'en',
            'enhancement_context' => [
                'career_pivot' => [
                    'is_pivot' => false,
                    'source_category' => 'software',
                    'target_category' => 'software',
                    'source_label_en' => 'Software Engineering',
                    'target_label_en' => 'Software Engineering',
                ],
            ],
        ]);
        $this->assertStringNotContainsString('CAREER-PIVOT BRIDGING MODE', $nonPivotPrompt);

        $pivotPrompt = EnhanceFromAnalysisPrompt::userPrompt([
            'language' => 'en',
            'enhancement_context' => [
                'career_pivot' => [
                    'is_pivot' => true,
                    'source_category' => 'ecommerce',
                    'target_category' => 'healthcare',
                    'source_label_en' => 'E-Commerce',
                    'target_label_en' => 'Healthcare & Pharmacy',
                ],
            ],
        ]);
        $this->assertStringContainsString('CAREER-PIVOT BRIDGING MODE (E-Commerce -> Healthcare & Pharmacy)', $pivotPrompt);
        $this->assertStringContainsString('bridging Professional Summary', $pivotPrompt);
        $this->assertStringContainsString('WITHOUT ever fabricating target-role employment', $pivotPrompt);
    }

    public function test_store_from_analysis_validates_gap_answers_preserves_jd_and_avoids_education_contamination(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Resume mentions "university" in Summary, with NO Education section heading.
        $resumeText = <<<'CV'
Fahad Al-Harbi
fahad@example.com | +966501112233

Summary
University graduate specializing in backend APIs and cloud deployments.
Built payment integrations reducing latency by 40%.

Experience
Backend Engineer | Acme Tech
- Delivered Laravel microservices serving 250 users.
CV;

        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'Backend Engineer',
            'job_description_input' => 'Looking for a Backend Engineer with Laravel, Redis, and Docker.',
            'input_method' => 'paste',
            'resume_text' => $resumeText,
            'score_total' => 62,
            'grade' => 'C',
            'criteria' => ['keywords' => ['score' => 14, 'max' => 30]],
            'strengths' => ['Clear structure'],
            'weaknesses' => ['Missing LinkedIn URL', 'Missing employment dates'],
            'keywords_found' => ['Laravel'],
            'keywords_missing' => ['Redis', 'Docker'],
            'quick_wins' => ['Add employment dates'],
            'ai_status' => AiStatus::Completed,
            'ai_feedback' => ['executive_summary' => 'Strong backend base; add dates and Redis/Docker.'],
        ]);

        // Reject unsafe javascript: LinkedIn URL in gap_answers.
        $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/analyses/{$analysis->id}/generate-cv", [
                'gap_answers' => [
                    'linkedin' => 'javascript:alert(1)',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['gap_answers.linkedin']);

        // Reject > 15 confirmed_keywords.
        $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/analyses/{$analysis->id}/generate-cv", [
                'gap_answers' => [
                    'confirmed_keywords' => array_map(fn (int $i): string => "Skill{$i}", range(1, 16)),
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['gap_answers.confirmed_keywords']);

        // Reject > 10 transferable_skills.
        $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/analyses/{$analysis->id}/generate-cv", [
                'gap_answers' => [
                    'transferable_skills' => array_map(fn (int $i): string => "Transferable{$i}", range(1, 11)),
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['gap_answers.transferable_skills']);

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $provider->shouldNotReceive('generateCv');
        $provider->shouldNotReceive('enhanceFromAnalysis');
        $this->app->instance(CvAiProvider::class, $provider);

        $response = $this->withHeader('X-Sirati-Async', '1')
            ->postJson("/api/analyses/{$analysis->id}/generate-cv", [
                'language' => 'en',
                'gap_answers' => [
                    'linkedin' => 'https://linkedin.com/in/fahad-harbi',
                    'experience_dates' => '2021 - Present',
                    'metric_answers' => [
                        [
                            'id' => 'metric_bullet_1',
                            'original_bullet' => 'Delivered Laravel microservices serving 250 users.',
                            'metric' => '99.9% uptime across 12 services',
                        ],
                    ],
                    'confirmed_keywords' => ['Redis', 'Docker'],
                    'transferable_skills' => ['Stakeholder Management'],
                    'career_pivot_confirmed' => true,
                ],
            ])
            ->assertCreated();

        $cv = GeneratedCv::findOrFail($response->json('data.id'));
        $payload = $cv->form_payload;

        $this->assertSame($analysis->id, $cv->source_analysis_id);
        $this->assertSame('enhance_from_analysis', $payload['mode']);
        $this->assertSame('Looking for a Backend Engineer with Laravel, Redis, and Docker.', $cv->job_description_input);
        $this->assertSame('https://linkedin.com/in/fahad-harbi', $cv->linkedin);
        // No Education heading existed — education_input must NOT be contaminated with Summary lines!
        $this->assertStringNotContainsString('payment integrations', (string) $cv->education_input);
        $this->assertSame($analysis->id, $payload['enhancement_context']['analysis_id']);
        $this->assertSame($resumeText, $payload['enhancement_context']['resume_text']);
        $this->assertSame(['Redis', 'Docker'], $payload['enhancement_context']['gap_answers']['confirmed_keywords']);
        $this->assertSame(['Stakeholder Management'], $payload['enhancement_context']['gap_answers']['transferable_skills']);
        $this->assertTrue($payload['enhancement_context']['gap_answers']['career_pivot_confirmed']);
        $this->assertIsArray($payload['enhancement_context']['career_pivot']);

        Queue::assertPushed(GenerateCvContentJob::class);
    }

    public function test_invariant_checker_catches_dropped_metrics_and_gap_answers_and_triggers_single_corrective_retry(): void
    {
        $user = User::factory()->create();

        $sourceResume = <<<'CV'
Reem Al-Dosari
reem@example.com | +966509998877

Experience
Data Analyst | Riyadh Bank
- Cut monthly reporting turnaround by 35% for 40 users.
- Managed 250,000 SAR analytics tooling budget.
CV;

        $formPayload = [
            'mode' => 'enhance_from_analysis',
            'full_name' => 'Reem Al-Dosari',
            'email' => 'reem@example.com',
            'phone' => '+966509998877',
            'linkedin' => 'linkedin.com/in/reem-dosari',
            'location' => 'Riyadh',
            'target_job_title' => 'Senior Data Analyst',
            'job_description_input' => 'SQL, Power BI, Python',
            'language' => 'en',
            'summary_input' => null,
            'skills_input' => 'SQL, Power BI, Python',
            'experience_input' => $sourceResume,
            'education_input' => '',
            'certifications_input' => null,
            'enhancement_context' => [
                'analysis_id' => 99,
                'resume_text' => $sourceResume,
                'score_total' => 60,
                'criteria' => [],
                'weaknesses' => ['Missing dates'],
                'quick_wins' => ['Add Power BI'],
                'ai_feedback' => null,
                'gap_answers' => [
                    'linkedin' => 'linkedin.com/in/reem-dosari',
                    'experience_dates' => '2021 - 2025',
                    'metric_answers' => [
                        ['id' => 'metric_bullet_1', 'original_bullet' => 'Built dashboards', 'metric' => '18 executive dashboards'],
                    ],
                    'confirmed_keywords' => ['Power BI', 'Python'],
                ],
            ],
        ];

        // First draft drops 35%, 250,000 SAR, 2021, 18, and Power BI.
        $brokenDraft = <<<'MD'
# Reem Al-Dosari
reem@example.com | +966509998877 | linkedin.com/in/reem-dosari

## Professional Summary
Data Analyst experienced in reporting and Python.

## Core Competencies
Analytics | SQL, Python

## Professional Experience
Data Analyst | Riyadh Bank | 2025
- Improved reporting turnaround for internal stakeholders.
MD;

        $checker = new PostGenerationInvariantChecker;
        $firstCheck = $checker->check($brokenDraft, $formPayload);
        $this->assertFalse($firstCheck['passed']);
        $this->assertNotEmpty($firstCheck['missing_source_metrics']);
        $this->assertNotEmpty($firstCheck['missing_gap_answers']);

        // Second draft preserves every metric and gap answer.
        $fixedDraft = <<<'MD'
# Reem Al-Dosari
reem@example.com | +966509998877 | linkedin.com/in/reem-dosari

## Professional Summary
Senior Data Analyst delivering SQL, Power BI, and Python analytics solutions.

## Core Competencies
Analytics | SQL, Power BI, Python

## Professional Experience
Data Analyst | Riyadh Bank | 2021 - 2025
- Cut monthly reporting turnaround by 35% for 40 users using SQL and Python.
- Managed 250,000 SAR analytics tooling budget with zero overruns.
- Built 18 executive dashboards in Power BI for leadership reporting.
MD;

        $secondCheck = $checker->check($fixedDraft, $formPayload);
        $this->assertTrue($secondCheck['passed'], 'Fixed draft should satisfy all invariants; missing: '.implode('; ', $secondCheck['all_missing']));

        $generatedCv = GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => 'Reem Al-Dosari',
            'email' => 'reem@example.com',
            'phone' => '+966509998877',
            'linkedin' => 'linkedin.com/in/reem-dosari',
            'location' => 'Riyadh',
            'target_job_title' => 'Senior Data Analyst',
            'job_description_input' => 'SQL, Power BI, Python',
            'language' => 'en',
            'skills_input' => 'SQL, Power BI, Python',
            'experience_input' => $sourceResume,
            'education_input' => '',
            'generated_markdown' => $sourceResume,
            'form_payload' => $formPayload,
            'ai_status' => AiStatus::Queued,
            'score_total' => 60,
            'grade' => 'C',
            'criteria' => [],
        ]);

        $calls = [];
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->once()->andReturnTrue();
        $provider->shouldNotReceive('generateCv');
        $provider->shouldReceive('enhanceFromAnalysis')
            ->twice()
            ->andReturnUsing(function (array $arg) use (&$calls, $brokenDraft, $fixedDraft): array {
                $calls[] = $arg;

                if (count($calls) === 1) {
                    return [
                        'cv_markdown' => $brokenDraft,
                        'headline' => 'Data Analyst',
                        'ats_notes' => ['Initial draft'],
                        'missing_information' => [],
                        'preserved_facts' => [],
                        'added_facts' => [],
                    ];
                }

                return [
                    'cv_markdown' => $fixedDraft,
                    'headline' => 'Senior Data Analyst',
                    'ats_notes' => ['Preserved metrics and added Power BI'],
                    'missing_information' => [],
                    'preserved_facts' => ['35% turnaround reduction', '250,000 SAR budget'],
                    'added_facts' => ['2021 - 2025 dates', '18 executive dashboards', 'Power BI'],
                ];
            });

        $scorer = app(AtsScoringService::class);
        (new GenerateCvContentJob($generatedCv->id))->handle($provider, $scorer);

        $this->assertCount(2, $calls);
        $this->assertArrayNotHasKey('_invariant_corrections', $calls[0]);
        $this->assertNotEmpty($calls[1]['_invariant_corrections'] ?? []);

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);
        $this->assertStringContainsString('35%', $generatedCv->generated_markdown);
        $this->assertStringContainsString('Power BI', $generatedCv->generated_markdown);

        // Path-independent scoring check: matches ScoreInput::fromMarkdownWithIdentity exactly (±0).
        $expectedScore = $scorer->scoreInput(ScoreInput::fromMarkdownWithIdentity(
            bodyMarkdown: $generatedCv->generated_markdown,
            targetJobTitle: 'Senior Data Analyst',
            fullName: 'Reem Al-Dosari',
            email: 'reem@example.com',
            phone: '+966509998877',
            linkedin: 'linkedin.com/in/reem-dosari',
            location: 'Riyadh',
            jobDescription: 'SQL, Power BI, Python',
        ));
        $this->assertSame($expectedScore['total'], $generatedCv->score_total);
    }

    public function test_openai_and_claude_providers_send_enhance_from_analysis_schema(): void
    {
        config([
            'services.openai.api_key' => 'test-openai-key',
            'services.anthropic.api_key' => 'test-anthropic-key',
        ]);

        $payload = [
            'cv_markdown' => "# Sara Test\nsara@example.com\n\n## Professional Summary\nExperienced engineer.",
            'headline' => 'Backend Engineer',
            'ats_notes' => ['Aligned skills with JD'],
            'missing_information' => [],
            'preserved_facts' => ['35% speedup'],
            'added_facts' => ['Docker'],
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'choices' => [['finish_reason' => 'stop', 'message' => ['content' => $encoded]]],
                'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 200],
            ], 200),
            'https://api.anthropic.com/v1/messages' => Http::response([
                'stop_reason' => 'end_turn',
                'content' => [['type' => 'text', 'text' => $encoded]],
                'usage' => ['input_tokens' => 500, 'output_tokens' => 200],
            ], 200),
        ]);

        $input = ['mode' => 'enhance_from_analysis', 'language' => 'en', 'target_job_title' => 'Backend Engineer'];

        $openAiResult = app(OpenAiCvService::class)->enhanceFromAnalysis($input);
        $claudeResult = app(ClaudeCvService::class)->enhanceFromAnalysis($input);

        $this->assertSame(['35% speedup'], $openAiResult['preserved_facts']);
        $this->assertSame(['Docker'], $claudeResult['added_facts']);

        Http::assertSent(function ($request): bool {
            $data = $request->data();
            if (str_contains($request->url(), 'openai.com')) {
                return ($data['max_tokens'] ?? null) === EnhanceFromAnalysisSchema::MAX_TOKENS
                    && ($data['response_format']['json_schema']['name'] ?? null) === EnhanceFromAnalysisSchema::NAME;
            }

            return ($data['max_tokens'] ?? null) === EnhanceFromAnalysisSchema::MAX_TOKENS
                && in_array('preserved_facts', $data['output_config']['format']['schema']['required'] ?? [], true);
        });
    }

    public function test_invariant_checker_preserves_multi_comma_decimals_dollar_boundaries_and_unit_isolation(): void
    {
        $checker = new PostGenerationInvariantChecker;

        // C11: Multi-comma numbers, decimal currency values, and dollar amounts followed by b/m/k-initial words.
        $source = "Scaled platform to 1,000,000 users and managed \$1,500,000 budget.\nSaved \$1,250.50 in cloud spend and \$250,000 marketing costs.";
        $payload = ['enhancement_context' => ['resume_text' => $source]];

        $preserved = $checker->check(
            "Scaled platform to 1,000,000 active users with a \$1,500,000 annual budget.\nReduced spend by \$1,250.50 and oversaw \$250,000 marketing budget.",
            $payload,
        );
        $this->assertTrue($preserved['passed'], 'Preserved metrics failed: '.implode('; ', $preserved['all_missing']));

        // Mutating decimal cents ($1,250.50 -> $1,250.99) must fail.
        $mutatedCents = $checker->check(
            "Scaled platform to 1,000,000 users and managed \$1,500,000 budget.\nSaved \$1,250.99 in cloud spend and \$250,000 marketing costs.",
            $payload,
        );
        $this->assertFalse($mutatedCents['passed']);

        // Decimal boundary: 50% must not match 1,250.50% and 35% must not match 35.5%.
        $decimalBoundaryPayload = ['enhancement_context' => ['resume_text' => 'Achieved 35% growth and 50% adoption.']];
        $falseDecimalMatch = $checker->check('Achieved 35.5% growth and 1,250.50% adoption.', $decimalBoundaryPayload);
        $this->assertFalse($falseDecimalMatch['passed']);
    }

    public function test_invariant_checker_verifies_multi_number_gap_answers_individually(): void
    {
        $checker = new PostGenerationInvariantChecker;

        // C12: Each numeric token in a multi-number metric answer keeps its own unit.
        $payload = [
            'enhancement_context' => [
                'resume_text' => '',
                'gap_answers' => [
                    'metric_answers' => [
                        ['id' => 'm1', 'metric' => 'Led 5 engineers to reduce latency by 40%'],
                        ['id' => 'm2', 'metric' => 'Managed $2.5M across 14 clients with 99.5% SLA'],
                    ],
                ],
            ],
        ];

        $verbatim = $checker->check(
            "- Led 5 engineers to reduce latency by 40%.\n- Managed \$2.5M across 14 clients with 99.5% SLA.",
            $payload,
        );
        $this->assertTrue($verbatim['passed'], 'Verbatim multi-number answers failed: '.implode('; ', $verbatim['all_missing']));

        // Dropping 40% while keeping 5 must fail.
        $droppedPercent = $checker->check(
            "- Led 5 engineers to reduce latency.\n- Managed \$2.5M across 14 clients with 99.5% SLA.",
            $payload,
        );
        $this->assertFalse($droppedPercent['passed']);

        // Dropping $2.5M scale (turning $2.5M into $2.5) must fail.
        $droppedScale = $checker->check(
            "- Led 5 engineers to reduce latency by 40%.\n- Managed \$2.5 across 14 clients with 99.5% SLA.",
            $payload,
        );
        $this->assertFalse($droppedScale['passed']);
    }

    public function test_invariant_checker_catches_plus_counts_distinct_unit_metrics_and_newline_adjacent_metrics(): void
    {
        $checker = new PostGenerationInvariantChecker;

        // C13(a): Plus-suffixed counts (10+, 50+) must be enforced.
        $plusPayload = ['enhancement_context' => ['resume_text' => '10+ years of experience delivering 50+ projects.']];
        $this->assertFalse($checker->check('Extensive experience delivering enterprise projects.', $plusPayload)['passed']);
        $this->assertTrue($checker->check('Over 10+ years delivering 50+ projects.', $plusPayload)['passed']);

        // C13(b): Same numeric core across distinct units (5 years, 5%, $5M) must not collide.
        $unitPayload = ['enhancement_context' => ['resume_text' => '5 years tenure, cut churn by 5%, owned $5M portfolio.']];
        $this->assertFalse($checker->check('5 years tenure in enterprise sales.', $unitPayload)['passed']);
        $this->assertFalse($checker->check('5 years tenure, cut churn by 5%.', $unitPayload)['passed']);
        $this->assertFalse($checker->check('5 years tenure, cut churn by 5%, owned $5 portfolio.', $unitPayload)['passed']);
        $this->assertTrue($checker->check('5 years tenure, reduced churn by 5%, managed $5M portfolio.', $unitPayload)['passed']);

        // C13(c): Year range followed by newline and metric must not be swallowed by phone stripping.
        $newlinePayload = ['enhancement_context' => ['resume_text' => "Senior Analyst | Acme | 2021 - 2024\n45% growth across 120 clients."]];
        $this->assertFalse($checker->check("Senior Analyst | Acme | 2021 - 2024\nStrong growth across clients.", $newlinePayload)['passed']);
        $this->assertTrue($checker->check("Senior Analyst | Acme | 2021 - 2024\nDelivered 45% growth across 120 clients.", $newlinePayload)['passed']);
    }

    public function test_job_keeps_valid_first_draft_and_logs_metadata_only_when_invariant_retry_throws(): void
    {
        $user = User::factory()->create();
        $piiName = 'Tariq Al-Qahtani';
        $piiEmail = 'tariq.private@example.com';
        $piiPhone = '+966551234567';

        $sourceResume = "{$piiName}\n{$piiEmail} | {$piiPhone}\nExperience\nEngineer | Acme\n- Cut costs by 35% for 40 users.";
        $firstDraft = "# {$piiName}\n{$piiEmail}\n\n## Professional Summary\nExperienced engineer.\n\n## Professional Experience\nEngineer | Acme\n- Reduced operational costs significantly.";

        $formPayload = [
            'mode' => 'enhance_from_analysis',
            'full_name' => $piiName,
            'email' => $piiEmail,
            'phone' => $piiPhone,
            'target_job_title' => 'Backend Engineer',
            'language' => 'en',
            'enhancement_context' => [
                'analysis_id' => 101,
                'resume_text' => $sourceResume,
                'gap_answers' => [],
            ],
        ];

        $generatedCv = GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => $piiName,
            'email' => $piiEmail,
            'phone' => $piiPhone,
            'target_job_title' => 'Backend Engineer',
            'language' => 'en',
            'skills_input' => 'PHP, Laravel',
            'experience_input' => $sourceResume,
            'education_input' => '',
            'generated_markdown' => $sourceResume,
            'form_payload' => $formPayload,
            'ai_status' => AiStatus::Queued,
            'score_total' => 60,
            'grade' => 'C',
            'criteria' => [],
        ]);

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->once()->andReturnTrue();
        $provider->shouldReceive('enhanceFromAnalysis')
            ->once()
            ->with($formPayload)
            ->andReturn([
                'cv_markdown' => $firstDraft,
                'headline' => 'Backend Engineer',
                'ats_notes' => [],
                'missing_information' => [],
                'preserved_facts' => [],
                'added_facts' => [],
            ]);
        $provider->shouldReceive('enhanceFromAnalysis')
            ->once()
            ->withArgs(fn (array $arg): bool => ! empty($arg['_invariant_corrections']))
            ->andThrow(new AiTruncationException('truncated'));

        $failedLogContext = null;
        Log::shouldReceive('warning')
            ->withArgs(function (string $message, array $context) use (&$failedLogContext): bool {
                if ($message === 'ai.enhance_from_analysis.invariant_retry_failed') {
                    $failedLogContext = $context;
                }

                return true;
            });
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        (new GenerateCvContentJob($generatedCv->id))->handle($provider, app(AtsScoringService::class));

        $generatedCv->refresh();
        $this->assertSame(AiStatus::Completed, $generatedCv->ai_status);
        $this->assertStringContainsString('Reduced operational costs significantly.', $generatedCv->generated_markdown);
        $this->assertSame([
            'generated_cv_id' => $generatedCv->id,
            'error_class' => AiTruncationException::class,
        ], $failedLogContext);

        $serialized = json_encode($failedLogContext, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($piiName, $serialized);
        $this->assertStringNotContainsString($piiEmail, $serialized);
        $this->assertStringNotContainsString($piiPhone, $serialized);
    }

    public function test_source_analysis_id_migration_down_drops_column_when_fk_is_absent(): void
    {
        $migration = require database_path('migrations/2026_12_12_000002_add_source_analysis_id_to_generated_cvs.php');

        $this->assertTrue(Schema::hasColumn('generated_cvs', 'source_analysis_id'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('generated_cvs', 'source_analysis_id'));

        // Restore column so subsequent tests / RefreshDatabase stay consistent.
        $migration->up();
        $this->assertTrue(Schema::hasColumn('generated_cvs', 'source_analysis_id'));
    }
}
