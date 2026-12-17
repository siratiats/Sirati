<?php

namespace Tests\Feature;

use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Pdf\GeminiPdfExtractor;
use App\Services\Pdf\PdftotextExtractor;
use App\Services\Pdf\TesseractPdfExtractor;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class CvImproverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CvTemplateSeeder::class);

        config([
            'services.pdf.pdftotext_binary' => '',
            'services.pdf.gemini_fallback_enabled' => false,
            'monetization.free.cv_improver_free_suggestions' => 3,
            'monetization.free.daily_cv_generations' => 1,
            'monetization.free.daily_analyses' => 2,
        ]);
    }

    public function test_upload_docx_creates_session_and_caches_duplicate_uploads_by_sha256(): void
    {
        $this->enforceMonetization();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $cvText = $this->sampleEnglishResumeText();
        $docxPath = $this->createTempDocx($cvText);

        try {
            $firstUpload = new UploadedFile(
                $docxPath,
                'candidate_cv.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                null,
                true,
            );

            $first = $this->postJson('/api/cv-improver/sessions', [
                'resume_file' => $firstUpload,
                'target_job_title' => 'Laravel Backend Developer',
            ]);

            $first->assertStatus(201)
                ->assertJsonPath('data.cached', false)
                ->assertJsonPath('data.language', 'en')
                ->assertJsonPath('data.original_filename', 'candidate_cv.docx')
                ->assertJsonPath('data.is_premium', false)
                ->assertJsonPath('data.free_preview_limit', 3);

            $analysisId = (int) $first->json('data.analysis_id');
            $this->assertGreaterThan(0, $analysisId);
            $this->assertGreaterThanOrEqual(
                (int) $first->json('data.baseline_score'),
                (int) $first->json('data.projected_score'),
            );
            $this->assertNotEmpty($first->json('data.suggestions'));
            $this->assertIsArray($first->json('data.enhancement_gaps.gaps'));

            // Re-uploading the exact same bytes hits SHA-256 cache (200, cached=true, same analysis_id).
            $secondUpload = new UploadedFile(
                $docxPath,
                'candidate_cv_copy.docx',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                null,
                true,
            );

            $second = $this->postJson('/api/cv-improver/sessions', [
                'resume_file' => $secondUpload,
                'target_job_title' => 'Laravel Backend Developer',
            ]);

            $second->assertStatus(200)
                ->assertJsonPath('data.cached', true)
                ->assertJsonPath('data.analysis_id', $analysisId);

            $this->assertSame(1, CvAnalysis::where('user_id', $user->id)->count());
        } finally {
            @unlink($docxPath);
        }
    }

    public function test_arabic_cv_detects_ar_language_and_produces_arabic_suggestions(): void
    {
        $this->enforceMonetization();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleArabicResumeText(),
            'target_job_title' => 'مهندس برمجيات',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.language', 'ar')
            ->assertJsonPath('data.target_job_title', 'مهندس برمجيات');

        $suggestions = $response->json('data.suggestions');
        $this->assertNotEmpty($suggestions);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $suggestions[0]['title']);
    }

    public function test_scanned_or_empty_pdf_is_rejected_with_actionable_422_and_docx_nudge(): void
    {
        $this->enforceMonetization();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Stub PDF extractors to simulate an image-only scanned PDF with zero extractable text.
        $pdftotext = $this->createMock(PdftotextExtractor::class);
        $pdftotext->method('preflight')->willReturn(['encrypted' => false, 'pages' => 1]);
        $pdftotext->method('extract')->willReturn(null);
        $pdftotext->method('wasBinaryAvailable')->willReturn(true);
        $this->app->instance(PdftotextExtractor::class, $pdftotext);

        $gemini = $this->createMock(GeminiPdfExtractor::class);
        $gemini->method('extract')->willReturn(null);
        $this->app->instance(GeminiPdfExtractor::class, $gemini);

        $tesseract = $this->createMock(TesseractPdfExtractor::class);
        $tesseract->method('extract')->willReturn(null);
        $this->app->instance(TesseractPdfExtractor::class, $tesseract);

        $scannedPdf = UploadedFile::fake()->createWithContent(
            'scanned_cv.pdf',
            "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF",
        );

        $response = $this->postJson('/api/cv-improver/sessions', [
            'resume_file' => $scannedPdf,
            'target_job_title' => 'Product Manager',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'SCANNED_OR_UNREADABLE_PDF')
            ->assertJsonPath('nudge_docx', true);
    }

    public function test_free_vs_premium_suggestion_locking_and_locked_apply_rejection(): void
    {
        $this->enforceMonetization();
        $freeUser = User::factory()->create();
        Sanctum::actingAs($freeUser);

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Laravel Backend Developer',
        ]);

        $session->assertStatus(201);
        $analysisId = (int) $session->json('data.analysis_id');
        $suggestions = $session->json('data.suggestions');

        $this->assertGreaterThan(3, count($suggestions), 'Expected >3 suggestions to exercise free preview gating.');
        $this->assertSame(3, (int) $session->json('data.unlocked_count'));
        $this->assertSame(count($suggestions) - 3, (int) $session->json('data.locked_count'));

        // First 3 are unlocked with non-null after; remaining are locked with redacted after.
        foreach ($suggestions as $idx => $item) {
            if ($idx < 3) {
                $this->assertFalse($item['locked']);
                $this->assertNotNull($item['after']);
            } else {
                $this->assertTrue($item['locked']);
                $this->assertNull($item['after']);
            }
        }

        // Submitting a locked suggestion key as a free user returns 402 paywall.
        $lockedKey = $suggestions[3]['key'];
        $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [$lockedKey],
            'confirmed_fact_keys' => $suggestions[3]['requires_fact_confirmation'] ? [$lockedKey] : [],
        ])
            ->assertStatus(402)
            ->assertJsonPath('feature', 'cv_improver_suggestions');

        // Upgrading the user to Premium immediately unlocks all suggestions on GET session.
        $freeUser->forceFill(['premium_until' => now()->addMonth()])->save();

        $refreshed = $this->getJson("/api/cv-improver/sessions/{$analysisId}");
        $refreshed->assertStatus(200)
            ->assertJsonPath('data.is_premium', true)
            ->assertJsonPath('data.locked_count', 0);

        foreach ($refreshed->json('data.suggestions') as $item) {
            $this->assertFalse($item['locked']);
            $this->assertNotNull($item['after']);
        }
    }

    public function test_hallucination_guard_requires_fact_confirmation_for_fact_bearing_suggestions(): void
    {
        $this->enforceMonetization();
        $proUser = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($proUser);

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Laravel Backend Developer',
        ]);
        $session->assertStatus(201);

        $analysisId = (int) $session->json('data.analysis_id');
        $suggestions = $session->json('data.suggestions');

        $factSuggestion = collect($suggestions)->firstWhere('requires_fact_confirmation', true);
        $this->assertNotNull($factSuggestion, 'Expected at least one fact-confirming suggestion.');

        // Missing confirmed_fact_keys -> 422 FACT_CONFIRMATION_REQUIRED
        $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [$factSuggestion['key']],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'FACT_CONFIRMATION_REQUIRED');

        // Unknown suggestion key -> 422 INVALID_SUGGESTION_KEY
        $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => ['non_existent_suggestion_key'],
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_SUGGESTION_KEY');

        // With explicit fact confirmation -> 201 Created
        $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [$factSuggestion['key']],
            'confirmed_fact_keys' => [$factSuggestion['key']],
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.confirmed_fact_keys', [$factSuggestion['key']]);
    }

    public function test_unauthorized_user_gets_404_on_session_link_show_and_apply(): void
    {
        $this->enforceMonetization();
        $owner = User::factory()->create();
        $other = User::factory()->create(['premium_until' => now()->addMonth()]);

        Sanctum::actingAs($owner);
        $created = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Laravel Backend Developer',
        ])->assertStatus(201);

        $analysisId = (int) $created->json('data.analysis_id');

        Sanctum::actingAs($other);

        $this->postJson('/api/cv-improver/sessions', ['analysis_id' => $analysisId])->assertStatus(404);
        $this->getJson("/api/cv-improver/sessions/{$analysisId}")->assertStatus(404);
        $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => ['summary_strengthen'],
        ])->assertStatus(404);
    }

    public function test_free_user_convert_produces_watermarked_preview_blocks_pdf_and_enforces_daily_quota(): void
    {
        $this->enforceMonetization();
        config(['monetization.free.daily_cv_generations' => 1]);

        $freeUser = User::factory()->create();
        Sanctum::actingAs($freeUser);

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Laravel Backend Developer',
        ])->assertStatus(201);

        $analysisId = (int) $session->json('data.analysis_id');
        $unlockedKeys = collect($session->json('data.suggestions'))
            ->filter(fn (array $s): bool => $s['locked'] === false && $s['requires_fact_confirmation'] === false)
            ->pluck('key')
            ->values()
            ->all();

        $this->assertNotEmpty($unlockedKeys);

        $applied = $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => $unlockedKeys,
            'language' => 'en',
        ]);

        $applied->assertStatus(201)
            ->assertJsonPath('data.analysis_id', $analysisId)
            ->assertJsonPath('data.applied_suggestion_keys', $unlockedKeys);

        $cvId = (int) $applied->json('data.generated_cv.id');
        $this->assertGreaterThan(0, $cvId);

        $cv = GeneratedCv::findOrFail($cvId);
        $this->assertSame($analysisId, $cv->source_analysis_id);

        // Preview works and is watermarked for free user.
        $preview = $this->getJson("/api/generated-cvs/{$cvId}/preview");
        $preview->assertStatus(200)
            ->assertJsonPath('data.is_watermarked', true)
            ->assertJsonPath('data.can_download', false);
        $this->assertNotEmpty($preview->json('data.html'));

        // PDF download is blocked by 402 paywall for free user.
        $this->getJson("/api/generated-cvs/{$cvId}/download")
            ->assertStatus(402)
            ->assertJsonPath('feature', 'cv_download');

        // Second apply hits daily_cv_quota (1/day) -> 402.
        $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [$unlockedKeys[0]],
        ])
            ->assertStatus(402)
            ->assertJsonPath('feature', 'daily_cv_quota');
    }

    public function test_premium_user_convert_allows_clean_preview_and_real_pdf_download(): void
    {
        $this->enforceMonetization();
        $proUser = User::factory()->create(['premium_until' => now()->addMonth()]);
        Sanctum::actingAs($proUser);

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Laravel Backend Developer',
        ])->assertStatus(201);

        $analysisId = (int) $session->json('data.analysis_id');
        $suggestions = $session->json('data.suggestions');
        $allKeys = array_column($suggestions, 'key');
        $factKeys = collect($suggestions)
            ->where('requires_fact_confirmation', true)
            ->pluck('key')
            ->values()
            ->all();

        $applied = $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => $allKeys,
            'confirmed_fact_keys' => $factKeys,
            'language' => 'en',
        ]);

        $applied->assertStatus(201);
        $cvId = (int) $applied->json('data.generated_cv.id');

        // Preview is clean (not watermarked) and downloadable.
        $this->getJson("/api/generated-cvs/{$cvId}/preview")
            ->assertStatus(200)
            ->assertJsonPath('data.is_watermarked', false)
            ->assertJsonPath('data.can_download', true);

        // Clean PDF download succeeds with real %PDF- bytes.
        $pdfResponse = $this->get("/api/generated-cvs/{$cvId}/download");
        $pdfResponse->assertStatus(200);
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', (string) $pdfResponse->getContent());
    }

    public function test_improver_fails_closed_with_503_in_production_when_monetization_unset(): void
    {
        config(['monetization.enabled' => null]);
        $this->app['env'] = 'production';

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Laravel Backend Developer',
        ])->assertStatus(503);
    }

    public function test_apply_preserves_multi_job_experience_projects_languages_and_original_skills(): void
    {
        config(['monetization.enabled' => true]);
        $user = User::factory()->create(['is_premium' => true]);
        Sanctum::actingAs($user);

        $richResume = <<<'CV'
Noura Al-Qahtani
Senior Backend Engineer
noura@example.com | +966 50 123 4567 | Riyadh, Saudi Arabia

## Professional Summary
Backend engineer experienced in distributed payment platforms and high-throughput microservices.

## Technical Skills
PHP, Laravel, Rust, GraphQL, Terraform, PostgreSQL

## Work History
Senior Software Engineer | Saudi FinTech Co | Riyadh | 2022 – Present
- Designed payment settlement pipelines processing 45% more daily transactions
- Reduced p99 API latency by 30% using Redis caching

Backend Developer | CloudOps Arabia | Jeddah | 2019 – 2022
- Built internal billing microservices and automated CI/CD deployments

## Education
B.Sc. in Computer Science | King Saud University | 2015 – 2019

## Projects
OpenPay Gateway | Lead Architect
- Built an open-source Saudi payment webhook verifier

## Languages
Arabic: Native | English: Fluent

## Awards
1st Place — Riyadh FinTech Hackathon 2023
CV;

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $richResume,
        ])->assertStatus(201);

        $this->assertSame('en', $session->json('data.language'));
        $analysisId = (int) $session->json('data.analysis_id');

        $applied = $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [],
        ])->assertStatus(201);

        $doc = $applied->json('data.generated_cv.document');
        $this->assertIsArray($doc);
        $this->assertGreaterThanOrEqual(2, count($doc['experience'] ?? []));
        $this->assertNotEmpty($doc['projects'] ?? []);
        $this->assertNotEmpty($doc['languages'] ?? []);

        $markdown = (string) $applied->json('data.generated_cv.generated_markdown');
        $this->assertStringContainsString('Rust', $markdown);
        $this->assertStringContainsString('Terraform', $markdown);
        $this->assertStringContainsString('OpenPay Gateway', $markdown);
        $this->assertStringContainsString('Riyadh FinTech Hackathon', $markdown);
    }

    public function test_apply_idempotency_key_replays_without_double_charging_daily_quota(): void
    {
        config([
            'monetization.enabled' => true,
            'monetization.free.daily_cv_generations' => 1,
        ]);
        $user = User::factory()->create(['is_premium' => false]);
        Sanctum::actingAs($user);

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
        ])->assertStatus(201);
        $analysisId = (int) $session->json('data.analysis_id');

        $headers = ['Idempotency-Key' => 'improver-idem-key-001'];
        $first = $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [],
        ], $headers)->assertStatus(201);

        $second = $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [],
        ], $headers)->assertStatus(200);

        $this->assertSame(
            $first->json('data.generated_cv.id'),
            $second->json('data.generated_cv.id'),
        );
    }

    public function test_gap_answers_cannot_bypass_locked_suggestions_or_fact_confirmation_and_binary_txt_is_rejected(): void
    {
        config([
            'monetization.enabled' => true,
            'monetization.free.cv_improver_free_suggestions' => 1,
        ]);
        $freeUser = User::factory()->create(['is_premium' => false]);
        Sanctum::actingAs($freeUser);

        // Binary payload disguised as .txt must fail upload validation (422).
        $binaryTxt = \Illuminate\Http\UploadedFile::fake()->createWithContent(
            'spoofed.txt',
            "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x01",
        );
        $this->postJson('/api/cv-improver/sessions', [
            'resume_file' => $binaryTxt,
        ])->assertStatus(422);

        $session = $this->postJson('/api/cv-improver/sessions', [
            'resume_text' => $this->sampleEnglishResumeText(),
            'target_job_title' => 'Senior Kubernetes Platform Engineer',
            'job_description' => 'Requires Kubernetes, Helm, Istio, Prometheus, ArgoCD, and Go.',
        ])->assertStatus(201);

        $analysisId = (int) $session->json('data.analysis_id');

        // Attempting to smuggle locked/unconfirmed gap_answers with suggestion_keys=[] must be blocked (402 or 422).
        $bypass = $this->postJson("/api/cv-improver/sessions/{$analysisId}/apply", [
            'suggestion_keys' => [],
            'confirmed_fact_keys' => [],
            'gap_answers' => [
                'confirmed_keywords' => ['Kubernetes', 'Helm'],
                'linkedin' => 'https://linkedin.com/in/attacker',
            ],
        ]);
        $this->assertContains($bypass->status(), [402, 422]);
    }

    private function createTempDocx(string $plainText): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sirati_cv_').'.docx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);

        $paragraphs = '';
        foreach (preg_split('/\R/u', $plainText) ?: [] as $line) {
            $escaped = htmlspecialchars($line, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $paragraphs .= "<w:p><w:r><w:t>{$escaped}</w:t></w:r></w:p>";
        }

        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            ."<w:body>{$paragraphs}</w:body></w:document>";

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'</Types>';

        $zip->addFromString('[Content_Types].xml', $contentTypesXml);
        $zip->addFromString('word/document.xml', $documentXml);
        $zip->close();

        return $path;
    }

    private function sampleEnglishResumeText(): string
    {
        return <<<'CV'
Salem Sayer
Laravel Backend Developer
salem@example.com | +966 59 189 0300

Summary
Responsible for building web applications and internal dashboards for business teams.

Skills
PHP, Laravel, SQL

Experience
Backend Developer, Sirati Labs
- Responsible for developing backend endpoints for internal portals.
- Worked on database queries and reporting pages for operations teams.
- Helped with release checklists and code reviews across the team.

Education
Bachelor of Computer Science, King Saud University
CV;
    }

    private function sampleArabicResumeText(): string
    {
        return <<<'CV'
سالم ساير
مهندس برمجيات
salem.ar@example.com | +966 59 189 0300

الملخص المهني
مسؤول عن تطوير تطبيقات الويب وواجهات البرمجة لفرق العمل الداخلية.

المهارات
PHP, Laravel, SQL

الخبرات العملية
مطور برمجيات، شركة سيرتي للتقنية
- مسؤول عن تطوير واجهات برمجة التطبيقات لأنظمة العمليات الداخلية.
- العمل على تحسين استعلامات قواعد البيانات وتقارير الأداء اليومية.

التعليم
بكالوريوس علوم الحاسب، جامعة الملك سعود
CV;
    }
}
