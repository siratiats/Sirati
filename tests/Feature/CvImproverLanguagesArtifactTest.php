<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\CvImprover\CvImproverApplyService;
use App\Services\CvTemplateRenderer;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class CvImproverLanguagesArtifactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('cv_pdfs');
        config(['monetization.enabled' => false]);
        $this->seed(CvTemplateSeeder::class);
    }

    private function makeAnalysis(User $user, string $resumeText, int $score = 72, string $targetJobTitle = 'Clinical Specialist'): CvAnalysis
    {
        return CvAnalysis::create([
            'user_id' => $user->id,
            'target_job_title' => $targetJobTitle,
            'input_method' => 'upload',
            'resume_text' => $resumeText,
            'score_total' => $score,
            'grade' => 'B',
            'criteria' => [],
            'strengths' => [],
            'weaknesses' => [],
            'keywords_found' => [],
            'keywords_missing' => [],
            'quick_wins' => [],
        ]);
    }

    private function twoColumnInterleavedResume(): string
    {
        return <<<'TXT'
Layla Mansour
Clinical Specialist

📧 layla.mansour@example.com | 📱 +966 500 123 456 | 📍 Riyadh, Saudi Arabia

Professional Summary
Clinical specialist with hands-on experience in hospital workflows, patient counseling, and medication safety.

Skills
🛠:
Arabic (Native)
English (Fluent)
Patient Counseling, Clinical Audits, Data Reporting

Professional Experience
Clinical Specialist | Al-Noor Medical Center | Riyadh | 2021 – Present
- Deliver clinical guidance and medication safety reviews across outpatient clinics.
- Coordinate documentation and inventory tracking with pharmacy teams.

Education
Bachelor of Pharmacy | King Saud University | 2016 – 2021

Language

Additionally trained in healthcare operations, stakeholder communication, and analytics for
clinical teams, enabling strong outcomes in quality assurance, patient engagement,
and cross-functional coordination.

👤:

Support operational efficiency through digital reporting tools, streamlining
audits, documentation, and inventory workflows.
Demonstrated strong commitment to continuous professional development and
clinical governance to drive both personal growth and institutional success.

👥:

Volunteering
Community Health Awareness Campaign | Riyadh | 2020
TXT;
    }

    public function test_improver_ai_path_renders_clean_languages_in_pdf_even_when_source_language_section_has_interleaved_prose(): void
    {
        $user = User::factory()->create();
        $analysis = $this->makeAnalysis($user, $this->twoColumnInterleavedResume(), 72);

        $aiMarkdown = <<<'MD'
## Professional Summary
Clinical specialist with hands-on experience in hospital workflows, patient counseling, and medication safety. Fluent in English with native Arabic.

## Core Competencies
Clinical Practice | Patient Counseling, Clinical Audits, Data Reporting

## Professional Experience
Clinical Specialist | Al-Noor Medical Center | Riyadh | 2021 – Present
- Deliver clinical guidance and medication safety reviews across outpatient clinics
- Coordinate documentation and inventory tracking with pharmacy teams

## Education
Bachelor of Pharmacy | King Saud University | 2016 – 2021

## Languages
Arabic: Native | English: Fluent
MD;

        $mockAi = Mockery::mock(CvAiProvider::class);
        $mockAi->shouldReceive('isConfigured')->andReturn(true);
        $mockAi->shouldReceive('enhanceFromAnalysis')->once()->andReturn([
            'cv_markdown' => $aiMarkdown,
            'headline' => 'Clinical Specialist',
        ]);
        $this->app->instance(CvAiProvider::class, $mockAi);

        $result = app(CvImproverApplyService::class)->apply($user, $analysis, [
            'language' => 'en',
            'suggestion_keys' => [],
        ]);

        /** @var GeneratedCv $cv */
        $cv = $result['generated_cv'];

        // Form ingestion must reject the interleaved prose block.
        $this->assertNull($cv->form_payload['languages_input'] ?? null);

        // Structured document must match the AI's clean languages.
        $docLanguages = $cv->cvDocument()->languages ?? [];
        $this->assertCount(2, $docLanguages);
        $this->assertSame(['Arabic', 'English'], array_map(static fn ($l): string => $l->name->en, $docLanguages));

        // Rule 6: Assert on the actual exported PDF artefact, not only the document layer.
        $response = app(CvTemplateRenderer::class)->downloadResponse($cv, 'ats-classic-professional', $user, 'en');
        $pdfBytes = (string) $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdfBytes);

        $pdfText = (new Parser)->parseContent($pdfBytes)->getText();
        $this->assertStringContainsString('Arabic', $pdfText);
        $this->assertStringContainsString('English', $pdfText);
        $this->assertStringNotContainsString('Additionally trained in healthcare operations', $pdfText);
        $this->assertStringNotContainsString('Demonstrated strong commitment', $pdfText);
    }

    public function test_improver_deterministic_fallback_drops_interleaved_prose_from_languages_and_pdf(): void
    {
        $user = User::factory()->create();
        $analysis = $this->makeAnalysis($user, $this->twoColumnInterleavedResume(), 72);

        $mockAi = Mockery::mock(CvAiProvider::class);
        $mockAi->shouldReceive('isConfigured')->andReturn(false);
        $this->app->instance(CvAiProvider::class, $mockAi);

        $result = app(CvImproverApplyService::class)->apply($user, $analysis, [
            'language' => 'en',
            'suggestion_keys' => [],
        ]);

        /** @var GeneratedCv $cv */
        $cv = $result['generated_cv'];

        $this->assertNull($cv->form_payload['languages_input'] ?? null);
        $this->assertEmpty($cv->cvDocument()->languages ?? []);

        $response = app(CvTemplateRenderer::class)->downloadResponse($cv, 'ats-classic-professional', $user, 'en');
        $pdfText = (new Parser)->parseContent((string) $response->getContent())->getText();
        $this->assertStringNotContainsString('Additionally trained in healthcare operations', $pdfText);
        $this->assertStringNotContainsString('Demonstrated strong commitment', $pdfText);
    }

    public function test_improver_preserves_genuine_multilingual_lists_up_to_eight_languages(): void
    {
        $user = User::factory()->create();
        $resume = <<<'TXT'
Omar Al-Harbi
Localization Lead
omar@example.com | +966 500 987 654

Professional Summary
Localization lead managing multilingual product launches across EMEA.

Experience
Localization Lead | Horizon Tech | Riyadh | 2020 – Present
- Managed translation QA across six regional markets.

Education
BA in Translation | Imam University | 2015 – 2019

Languages
🌐
Arabic: Native
English: Fluent (C2)
French: Intermediate (B2)
German: Intermediate (B1)
Spanish: Conversational (A2)
Turkish: Basic (A1)
TXT;

        $analysis = $this->makeAnalysis($user, $resume, 75);

        $mockAi = Mockery::mock(CvAiProvider::class);
        $mockAi->shouldReceive('isConfigured')->andReturn(false);
        $this->app->instance(CvAiProvider::class, $mockAi);

        $result = app(CvImproverApplyService::class)->apply($user, $analysis, [
            'language' => 'en',
            'suggestion_keys' => [],
        ]);

        /** @var GeneratedCv $cv */
        $cv = $result['generated_cv'];
        $docLanguages = $cv->cvDocument()->languages ?? [];

        $this->assertCount(6, $docLanguages);
        $this->assertSame(
            ['Arabic', 'English', 'French', 'German', 'Spanish', 'Turkish'],
            array_map(static fn ($l): string => $l->name->en, $docLanguages),
        );
        $this->assertStringNotContainsString('🌐', (string) ($cv->form_payload['languages_input'] ?? ''));
    }
}
