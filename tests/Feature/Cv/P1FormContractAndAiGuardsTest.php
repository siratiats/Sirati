<?php

namespace Tests\Feature\Cv;

use App\Contracts\CvAiProvider;
use App\Cv\CvDocument;
use App\Cv\EducationEntry;
use App\Cv\LegacySectionParser;
use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\EnhanceCvFieldResultGuard;
use App\Services\Ai\PostGenerationInvariantChecker;
use App\Services\Ai\Prompts\CvMarkdownFormat;
use App\Services\Ai\Prompts\EnhanceCvFieldSystemPrompt;
use App\Services\Ai\Prompts\GenerateCvPrompt;
use App\Support\SafeAiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class P1FormContractAndAiGuardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'monetization.enabled' => true,
            'monetization.free.daily_cv_generations' => 5,
            'monetization.free.daily_cv_edit_regenerations' => 5,
            'monetization.free.enhancements' => 10,
            'services.openai.api_key' => null,
            'services.claude.api_key' => null,
            'services.gemini.api_key' => null,
            'services.deepinfra.api_key' => null,
        ]);
    }

    public function test_fresh_graduate_and_projects_paths_relax_experience_min_and_persist_languages_and_projects(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Fresh graduate with empty experience succeeds and persists languages/projects in CvDocument
        $res = $this->postJson('/api/generated-cvs', [
            'full_name' => 'Noura Al-Qahtani',
            'email' => 'noura@example.com',
            'phone' => '+966501112233',
            'location' => 'Riyadh, Saudi Arabia',
            'target_job_title' => 'Junior Data Analyst',
            'language' => 'en',
            'skills_input' => 'SQL, Python, Excel, Power BI',
            'is_fresh_graduate' => true,
            'experience_input' => '',
            'projects_input' => "Retail Sales Dashboard | Team Lead\n- Built interactive Power BI KPI boards for capstone retail dataset.",
            'languages_input' => 'Arabic: Native, English: Fluent',
            'education_input' => 'Bachelor of Computer Science | King Saud University | 2021 - 2025',
        ])->assertCreated();

        $cvId = (int) $res->json('data.id');
        $cv = GeneratedCv::findOrFail($cvId);
        $doc = $cv->cvDocument();

        $this->assertTrue((bool) $res->json('data.is_fresh_graduate'));
        $this->assertSame('Arabic: Native, English: Fluent', $res->json('data.languages_input'));
        $this->assertCount(2, $doc->languages ?? []);
        $this->assertSame('Arabic', $doc->languages[0]->name->resolve('en'));
        $this->assertSame('Native', $doc->languages[0]->level->resolve('en'));
        $this->assertCount(1, $doc->projects ?? []);
        $this->assertSame('Retail Sales Dashboard', $doc->projects[0]->name->resolve('en'));

        // Non-graduate without sufficient projects STILL fails 422 on short experience_input
        $this->postJson('/api/generated-cvs', [
            'full_name' => 'Regular Applicant',
            'email' => 'reg@example.com',
            'phone' => '+966501112244',
            'target_job_title' => 'Backend Developer',
            'language' => 'en',
            'skills_input' => 'PHP, Laravel',
            'is_fresh_graduate' => false,
            'experience_input' => 'Too short',
            'education_input' => 'BSc Computer Science | 2020 - 2024',
        ])->assertUnprocessable()->assertJsonValidationErrors(['experience_input']);
    }

    public function test_education_is_current_and_certification_commas_are_preserved_across_parser_and_document(): void
    {
        $edus = LegacySectionParser::education("BSc Software Engineering | KSU | 2023 - Present\nGPA 3.8", 'en');
        $this->assertCount(1, $edus);
        $this->assertTrue($edus[0]->isCurrent);
        $this->assertNull($edus[0]->endDate);

        $arEdus = LegacySectionParser::education("بكالوريوس علوم الحاسب | جامعة الملك سعود | 2023 - حتى الآن", 'ar');
        $this->assertTrue($arEdus[0]->isCurrent);
        $this->assertNull($arEdus[0]->endDate);

        $doc = new CvDocument(
            exportLanguage: 'en',
            education: $edus,
        );
        $resolved = $doc->resolve('en');
        $rendered = $resolved->structuredSections[0]['entries'][0]['date_range'] ?? '';
        $this->assertSame('2023 – Present', $rendered);

        // Arbitary comma-containing certification names must NOT split into issuer
        foreach ([
            '- Six Sigma, Green Belt',
            '- Health, Safety and Environment Fundamentals',
            '- AWS Certified Developer, Associate Level',
        ] as $line) {
            $certs = LegacySectionParser::certifications($line, 'en');
            $this->assertCount(1, $certs);
            $expected = ltrim($line, '- ');
            $this->assertSame($expected, $certs[0]->name->resolve('en'));
            $this->assertSame('', $certs[0]->issuer->resolve('en'));
        }
    }

    public function test_generate_cv_invariant_checker_catches_fabricated_metrics_including_jd_numbers_and_triggers_retry(): void
    {
        $checker = new PostGenerationInvariantChecker;

        // Number appears ONLY in job_description_input -> still fabricated if inserted into CV!
        $payload = [
            'summary_input' => 'Backend engineer experienced in Laravel APIs.',
            'skills_input' => 'PHP, Laravel, MySQL',
            'experience_input' => 'Software Engineer | Riyadh Tech | 2022 - 2025\n- Maintained internal REST APIs for billing team.',
            'education_input' => 'BSc Computer Science | 2018 - 2022',
            'job_description_input' => 'Must handle 50000 users and raise conversion by 35%.',
        ];

        $fabricatedMarkdown = "## Professional Summary\nEngineered APIs serving 50000 users.\n\n## Professional Experience\nSoftware Engineer | Riyadh Tech | 2022 - 2025\n- Improved billing conversion by 35% and cut latency by 45%.";
        $result = $checker->checkGeneratedCv($fabricatedMarkdown, $payload);

        $this->assertFalse($result['passed']);
        $this->assertNotEmpty($result['fabricated_metrics']);

        // When user actually supplied 12% and 40000 in experience, valid CV passes cleanly
        $payloadWithFact = [
            ...$payload,
            'experience_input' => "Software Engineer | Riyadh Tech | 2022 - 2025\n- Reduced billing API latency by ١٢٪ across 40,000 clients.",
        ];
        $groundedMarkdown = "## Professional Experience\nSoftware Engineer | Riyadh Tech | 2022 - 2025\n- Reduced API latency by 12% for 40,000 clients.";
        $cleanCheck = $checker->checkGeneratedCv($groundedMarkdown, $payloadWithFact);
        $this->assertTrue($cleanCheck['passed']);

        // Job retry wiring check
        $user = User::factory()->create();
        $cv = GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => 'Fact User',
            'email' => 'fact@example.com',
            'phone' => '+966500000001',
            'target_job_title' => 'Backend Engineer',
            'language' => 'en',
            'summary_input' => $payload['summary_input'],
            'skills_input' => $payload['skills_input'],
            'experience_input' => $payload['experience_input'],
            'education_input' => $payload['education_input'],
            'generated_markdown' => '',
            'form_payload' => $payload,
            'ai_status' => AiStatus::Queued,
        ]);

        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturn(true);
        $provider->shouldReceive('generateCv')
            ->once()
            ->withArgs(fn (array $arg): bool => ! isset($arg['_invariant_corrections']))
            ->andReturn(['cv_markdown' => $fabricatedMarkdown, 'headline' => 'Backend Engineer']);
        $provider->shouldReceive('generateCv')
            ->once()
            ->withArgs(fn (array $arg): bool => ! empty($arg['_invariant_corrections']))
            ->andReturn([
                'cv_markdown' => "## Professional Experience\nSoftware Engineer | Riyadh Tech | 2022 - 2025\n- Maintained internal REST APIs for billing team.",
                'headline' => 'Backend Engineer',
            ]);

        (new GenerateCvContentJob($cv->id))->handle($provider, app(\App\Services\AtsScoringService::class));

        $cv->refresh();
        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertStringNotContainsString('45%', (string) $cv->generated_markdown);
    }

    public function test_prompts_and_field_guard_enforce_language_headers_flat_skills_and_metric_detection(): void
    {
        $enExpPrompt = EnhanceCvFieldSystemPrompt::for('experience', 'en');
        $this->assertStringContainsString('Title | Company | City | Start – End', $enExpPrompt);
        $this->assertStringNotContainsString('قدت', $enExpPrompt);

        $arExpPrompt = EnhanceCvFieldSystemPrompt::for('experience', 'ar');
        $this->assertStringContainsString('قدت', $arExpPrompt);
        $this->assertStringContainsString('Arabic register', $arExpPrompt);

        $skillsPrompt = EnhanceCvFieldSystemPrompt::for('skills', 'en');
        $this->assertStringContainsString('comma-separated', $skillsPrompt);
        $this->assertStringNotContainsString('Group skills into', $skillsPrompt);

        $this->assertStringContainsString('1-5 concise 1-line ATS achievement bullets', CvMarkdownFormat::instructions());
        $this->assertStringContainsString('quantify ONLY with numbers present', GenerateCvPrompt::systemPrompt());

        // Guard detects fabricated %/currency metrics while skipping non-company phrases like "in March" / "for Scale"
        $guardResult = (new EnhanceCvFieldResultGuard)->enforce([
            'enhanced_text' => 'Built services for Scale with Python at March reducing latency by 42% and saving $15K.',
            'changes_made' => [],
            'missing_facts' => [],
            'ats_keywords_added' => [],
            'unverified_claims' => [],
        ], 'Built services with Python reducing latency.', 'en');

        $kinds = array_column($guardResult['unverified_claims'], 'kind');
        $texts = array_column($guardResult['unverified_claims'], 'text');
        $this->assertContains('metric', $kinds);
        $this->assertContains('42%', $texts);
        $this->assertNotContains('Scale', $texts);
        $this->assertNotContains('March', $texts);
    }

    public function test_enhance_endpoints_and_resource_sanitize_errors_without_fake_boilerplate(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // enhance-job-description unconfigured with empty JD returns empty description (not fake boilerplate)
        $jdRes = $this->postJson('/api/generated-cvs/enhance-job-description', [
            'target_job_title' => 'Product Manager',
            'job_description' => '',
            'language' => 'en',
        ])->assertOk();
        $this->assertSame('not_configured', $jdRes->json('data.ai_status'));
        $this->assertSame('', $jdRes->json('data.enhanced_description'));

        // enhance-field failure exposes ai_status=failed and sanitized error
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturn(true);
        $provider->shouldReceive('enhanceCvField')->andThrow(new \RuntimeException('cURL error 28: Operation timed out on api.openai.com sk-secret'));
        $this->app->instance(CvAiProvider::class, $provider);

        $fieldRes = $this->actingAs($user)->postJson('/api/generated-cvs/enhance-field', [
            'field' => 'summary',
            'draft' => 'Experienced product manager building SaaS tools.',
            'job_title' => 'Product Manager',
            'language' => 'ar',
        ])->assertOk();

        $this->assertSame('failed', $fieldRes->json('data.ai_status'));
        $this->assertStringNotContainsString('sk-secret', (string) $fieldRes->json('data.ai_error'));
        $this->assertStringNotContainsString('openai.com', (string) $fieldRes->json('data.ai_error'));

        // Resource sanitizes raw stored ai_error
        $sanitized = SafeAiError::sanitize('HTTP 429 rate limit exceeded https://internal.example', 'ar');
        $this->assertNotNull($sanitized);
        $this->assertStringNotContainsString('https://', $sanitized);

        // from-analysis does NOT inject editorial "تحسينات مطلوبة:" into experience_input
        $analysis = CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => 'PHP Developer',
            'input_method' => 'paste',
            'resume_text' => "## Experience\nPHP Developer | Saudi Co | 2021 - 2024\n- Built REST APIs.",
            'strengths' => ['Clear structure'],
            'weaknesses' => ['Add LinkedIn profile'],
            'quick_wins' => ['Add LinkedIn profile', 'Quantify API latency'],
            'score_total' => 60,
            'grade' => 'C',
            'criteria' => [],
            'keywords_found' => ['PHP'],
            'keywords_missing' => ['Laravel'],
            'ai_status' => AiStatus::Completed,
        ]);

        $fromAnalysis = $this->postJson("/api/cv-analyses/{$analysis->id}/generated-cv", [
            'email' => 'dev@example.com',
            'phone' => '+966501234567',
        ])->assertCreated();

        $this->assertStringNotContainsString('تحسينات مطلوبة', (string) $fromAnalysis->json('data.experience_input'));
    }
}
