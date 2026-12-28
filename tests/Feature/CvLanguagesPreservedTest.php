<?php

namespace Tests\Feature;

use App\Contracts\CvAiProvider;
use App\Cv\CvDocument;
use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\AtsScoringService;
use App\Services\CvImprover\CvImproverApplyService;
use App\Services\CvTemplateRenderer;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

/** A language the user listed reaches the screen text, the document and the PDF on every path. */
class CvLanguagesPreservedTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = "## Professional Summary\nBackend engineer.\n\n## Professional Experience\nEngineer | Acme | 2019 – 2023\n- Built APIs.\n\n## Education\nBSc | KSU | 2018";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('cv_pdfs');
        config(['monetization.enabled' => false]);
        $this->seed(CvTemplateSeeder::class);
        Queue::fake();
    }

    private function form(array $overrides = []): array
    {
        return [
            'full_name' => 'Layla Test', 'email' => 'layla@example.com', 'phone' => '+966501112233', 'linkedin' => null, 'location' => 'Riyadh',
            'target_job_title' => 'Engineer', 'job_description_input' => null, 'language' => 'en', 'summary_input' => 'Backend engineer',
            'skills_input' => 'PHP, SQL', 'experience_input' => "Engineer at Acme, 2019 - 2023.\nBuilt APIs for the billing team and wrote the documentation for it.",
            'education_input' => 'BSc KSU 2018', 'certifications_input' => null, 'projects_input' => null, 'is_fresh_graduate' => false,
            'languages_input' => "Turkish: Native\nArabic: Fluent\nPortuguese: Basic", ...$overrides,
        ];
    }

    private function provider(string $method, string $markdown): CvAiProvider
    {
        $provider = Mockery::mock(CvAiProvider::class);
        $provider->shouldReceive('isConfigured')->andReturnTrue();
        $provider->shouldReceive($method)->andReturn(['cv_markdown' => $markdown, 'headline' => 'Engineer']);
        $this->app->instance(CvAiProvider::class, $provider);

        return $provider;
    }

    private function storedCv(User $user, array $form, AiStatus $status, string $languages = ''): GeneratedCv
    {
        $markdown = self::BODY.$languages;

        return GeneratedCv::create([
            ...array_diff_key($form, array_flip(['languages_input', 'projects_input', 'is_fresh_graduate'])), 'user_id' => $user->id, 'form_payload' => $form,
            'generated_markdown' => $markdown, 'document' => CvDocument::fromLegacy($form)->overlayGeneratedMarkdown($markdown, 'en', null, $form)->toArray(),
            'ai_status' => $status, 'ai_output' => ['cv_markdown' => $markdown], 'score_total' => 70, 'grade' => 'B', 'criteria' => [],
        ]);
    }

    /** @param  list<string>  $names */
    private function assertLanguages(array $names, GeneratedCv $cv, string $language = 'en'): void
    {
        $this->assertSame(AiStatus::Completed, $cv->ai_status);
        $this->assertSame($names, array_map(static fn ($l): string => $l->name->resolve($language), $cv->cvDocument()->languages ?? []));
        foreach ($names as $name) {
            $this->assertStringContainsString($name, $cv->generated_markdown);
        }
    }

    private function pdfText(GeneratedCv $cv): string
    {
        $response = app(CvTemplateRenderer::class)->downloadResponse($cv, 'ats-classic-professional', $cv->user, 'en');

        return (new Parser)->parseContent((string) $response->getContent())->getText();
    }

    #[DataProvider('pathProvider')]
    public function test_a_typed_language_the_ai_left_out_is_kept(string $path, string $section, array $expected): void
    {
        $provider = $this->provider('generateCv', self::BODY.$section);
        Sanctum::actingAs($user = User::factory()->create());

        if ($path === 'create') {
            $id = $this->postJson('/api/generated-cvs', $this->form())->assertCreated()->json('data.id');
            $cv = GeneratedCv::findOrFail($id);
        } else {
            $cv = $this->storedCv($user, $this->form(), match ($path) {
                'job' => AiStatus::Queued, 'retry' => AiStatus::Failed, default => AiStatus::Completed,
            });
            match ($path) {
                'job' => (new GenerateCvContentJob($cv->id))->handle($provider, app(AtsScoringService::class)),
                'retry' => $this->postJson("/api/generated-cvs/{$cv->id}/retry")->assertOk(),
                'edit' => $this->withHeaders(['X-Sirati-Async' => '0'])->putJson("/api/generated-cvs/{$cv->id}", $this->form(['summary_input' => 'Changed']))->assertOk(),
            };
        }

        $cv->refresh();
        $this->assertLanguages($expected, $cv);
        if ($path === 'job') {
            $pdf = $this->pdfText($cv);
            foreach ($expected as $name) {
                $this->assertStringContainsString($name, $pdf);
            }
        }
    }

    public static function pathProvider(): array
    {
        $cases = [];
        foreach (['create', 'edit', 'retry', 'job'] as $path) {
            $cases["{$path}, first one dropped"] = [$path, "\n\n## Languages\nArabic: Fluent | Portuguese: Basic", ['Arabic', 'Portuguese', 'Turkish']];
            $cases["{$path}, whole section dropped"] = [$path, '', ['Turkish', 'Arabic', 'Portuguese']];
        }

        return $cases;
    }

    public function test_a_restored_language_never_takes_another_languages_translation(): void
    {
        $this->provider('generateCv', self::BODY."\n\n## Languages\nArabic: Fluent | Portuguese: Basic");
        Sanctum::actingAs($user = User::factory()->create());
        $cv = $this->storedCv($user, $this->form(), AiStatus::Completed, "\n\n## Languages\nTurkish: Native | Arabic: Fluent | Portuguese: Basic");
        $document = $cv->cvDocument()->toArray();
        $arabic = ['Turkish' => 'التركية', 'Arabic' => 'العربية', 'Portuguese' => 'البرتغالية'];
        foreach ($document['languages'] as &$entry) {
            $entry['name']['ar'] = $arabic[$entry['name']['en']];
        }
        unset($entry);
        $cv->update(['document' => $document]);

        $this->withHeaders(['X-Sirati-Async' => '0'])->putJson("/api/generated-cvs/{$cv->id}", $this->form(['summary_input' => 'Changed']))->assertOk();

        $languages = $cv->refresh()->cvDocument()->languages;
        $this->assertCount(3, $languages);
        foreach ($languages as $entry) {
            $this->assertSame($arabic[$entry->name->en], $entry->name->ar);
        }
    }

    public function test_arabic_input_for_an_english_cv_is_restored_in_english(): void
    {
        $provider = $this->provider('generateCv', self::BODY."\n\n## Languages\nArabic: Native");
        $cv = $this->storedCv(User::factory()->create(), $this->form(['languages_input' => 'العربية: اللغة الأم | اليابانية: متوسط']), AiStatus::Queued);
        (new GenerateCvContentJob($cv->id))->handle($provider, app(AtsScoringService::class));

        $this->assertLanguages(['Arabic', 'Japanese'], $cv->refresh());
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $cv->generated_markdown);
    }

    #[DataProvider('improverProvider')]
    public function test_improver_keeps_uploaded_languages_that_stand_next_to_prose(?string $aiSection): void
    {
        $prose = 'I use these languages daily with clients, suppliers, and colleagues across the whole region.';
        $analysis = CvAnalysis::create([
            'user_id' => ($user = User::factory()->create())->id, 'target_job_title' => 'Engineer', 'input_method' => 'upload',
            'resume_text' => "Layla Test\nlayla@example.com | +966501112233\n\nExperience\nEngineer | Acme | 2019 – 2023\n- Built APIs.\n\nEducation\nBSc | KSU | 2018\n\nLanguages\nTurkish - Native\nArabic - Fluent\n{$prose}",
            'score_total' => 60, 'grade' => 'C', 'criteria' => [], 'strengths' => [], 'weaknesses' => [], 'keywords_found' => [], 'keywords_missing' => [], 'quick_wins' => [],
        ]);
        if ($aiSection === null) {
            $provider = Mockery::mock(CvAiProvider::class);
            $provider->shouldReceive('isConfigured')->andReturnFalse();
            $this->app->instance(CvAiProvider::class, $provider);
        } else {
            $this->provider('enhanceFromAnalysis', self::BODY.$aiSection);
        }

        $cv = app(CvImproverApplyService::class)->apply($user, $analysis, ['language' => 'en', 'suggestion_keys' => []])['generated_cv'];

        $this->assertSame("Turkish: Native\nArabic: Fluent", $cv->form_payload['languages_input']);
        $this->assertEqualsCanonicalizing(['Turkish', 'Arabic'], array_map(static fn ($l): string => $l->name->en, $cv->cvDocument()->languages ?? []));
        $this->assertStringContainsString('Turkish', $cv->generated_markdown);
        $pdf = $this->pdfText($cv);
        $this->assertStringContainsString('Turkish', $pdf);
        $this->assertStringContainsString('Arabic', $pdf);
        $this->assertStringNotContainsString('daily with clients', $pdf);
    }

    public static function improverProvider(): array
    {
        return ['without AI' => [null], 'AI drops one' => ["\n\n## Languages\nArabic: Fluent"], 'AI drops the section' => ['']];
    }

    private function analysis(User $user, string $languages): CvAnalysis
    {
        return CvAnalysis::create([
            'user_id' => $user->id, 'target_job_title' => 'Engineer', 'input_method' => 'upload',
            'resume_text' => "Layla Test\nlayla@example.com | +966501112233\n\nExperience\nEngineer | Acme | 2019 – 2023\n- Built APIs.\n- Managed French clients.\n\nEducation\nBSc | KSU | 2018{$languages}",
            'score_total' => 60, 'grade' => 'C', 'criteria' => [], 'strengths' => [], 'weaknesses' => [], 'keywords_found' => [], 'keywords_missing' => [], 'quick_wins' => [],
        ]);
    }

    private function generateFromAnalysis(string $uploaded, string $aiSection, bool $queued = false): GeneratedCv
    {
        $provider = $this->provider('enhanceFromAnalysis', self::BODY.$aiSection);
        Sanctum::actingAs($user = User::factory()->create());
        $id = $this->withHeaders(['X-Sirati-Async' => $queued ? '1' : '0'])
            ->postJson("/api/analyses/{$this->analysis($user, $uploaded)->id}/generate-cv", ['language' => 'en'])->assertCreated()->json('data.id');
        if ($queued) {
            (new GenerateCvContentJob($id))->handle($provider, app(AtsScoringService::class));
        }

        return GeneratedCv::findOrFail($id);
    }

    #[DataProvider('analysisProvider')]
    public function test_cv_from_an_analysis_keeps_the_uploaded_languages(bool $queued, string $uploaded, string $aiSection, array $expected): void
    {
        $cv = $this->generateFromAnalysis($uploaded, $aiSection, $queued);

        $this->assertLanguages($expected, $cv);
        $pdf = $this->pdfText($cv);
        foreach ($expected as $name) {
            $this->assertStringContainsString($name, $pdf);
        }
    }

    public static function analysisProvider(): array
    {
        $dropped = "\n\n## Languages\nArabic: Fluent";
        $list = "\n\nLanguages\nTurkish - Native\nArabic - Fluent\n\nInterests\nFootball\nChess";
        $cases = [];
        foreach (['request' => false, 'job' => true] as $path => $queued) {
            $cases["{$path}, one dropped"] = [$queued, $list, $dropped, ['Arabic', 'Turkish']];
            $cases["{$path}, section dropped"] = [$queued, $list, '', ['Turkish', 'Arabic']];
            $cases["{$path}, nothing dropped"] = [$queued, $list, "\n\n## Languages\nTurkish: Native | Arabic: Fluent", ['Turkish', 'Arabic']];
            $cases["{$path}, Arabic upload"] = [$queued, "\n\nالمهارات اللغوية\nالتركية: اللغة الأم\nالعربية: طلاقة", $dropped, ['Arabic', 'Turkish']];
        }

        return $cases;
    }

    public function test_cv_from_an_analysis_without_languages_gets_no_languages_section(): void
    {
        $cv = $this->generateFromAnalysis("\n\nProgramming Languages\nPHP: Advanced\nPython: Basic", '');

        $this->assertSame([], $cv->cvDocument()->languages ?? []);
        $this->assertStringNotContainsString('Languages', $cv->generated_markdown);
        $this->assertNull($cv->form_payload['languages_input']);
    }

    public function test_a_language_removed_in_the_form_stays_removed_after_an_analysis(): void
    {
        $cv = $this->generateFromAnalysis("\n\nLanguages\nTurkish - Native\nArabic - Fluent", '');
        $this->provider('generateCv', self::BODY."\n\n## Languages\nArabic: Fluent");

        $this->withHeaders(['X-Sirati-Async' => '0'])->putJson("/api/generated-cvs/{$cv->id}", $this->form(['languages_input' => 'Arabic: Fluent']))->assertOk();

        $this->assertLanguages(['Arabic'], $cv->refresh());
        $this->assertStringNotContainsString('Turkish', $cv->generated_markdown);
    }

    #[DataProvider('improverHeadingProvider')]
    public function test_improver_reads_languages_under_any_heading(string $heading, string $entries, string $language, array $expected, ?string $aiSection): void
    {
        $analysis = $this->analysis($user = User::factory()->create(), "\n\n{$heading}\n{$entries}\n\nReferences\nAvailable on request");
        if ($aiSection === null) {
            $provider = Mockery::mock(CvAiProvider::class);
            $provider->shouldReceive('isConfigured')->andReturnFalse();
            $this->app->instance(CvAiProvider::class, $provider);
        } else {
            $this->provider('enhanceFromAnalysis', self::BODY.$aiSection);
        }

        $cv = app(CvImproverApplyService::class)->apply($user, $analysis, ['language' => $language, 'suggestion_keys' => []])['generated_cv'];

        $names = array_map(static fn ($l): string => $l->name->resolve($language), $cv->cvDocument()->languages ?? []);
        $this->assertEqualsCanonicalizing($expected, $names);
        $this->assertSame('BSc | KSU | 2018', $cv->form_payload['education_input']);
        $this->assertStringNotContainsString($heading, $cv->generated_markdown);
        foreach ($expected as $name) {
            $this->assertSame(1, substr_count($cv->generated_markdown, $name));
            if ($language === 'en') {
                $this->assertStringContainsString($name, $this->pdfText($cv));
            }
        }
    }

    public static function improverHeadingProvider(): array
    {
        $cases = [];
        $ai = ['without AI' => null, 'AI drops one' => "\n\n## Languages\nHindi: Basic", 'AI drops the section' => ''];
        foreach (['Language Skills', 'LANGUAGE PROFICIENCY:', '**Spoken Languages**', '## Foreign Languages', 'المهارات اللغوية'] as $heading) {
            foreach ($ai as $name => $section) {
                $cases["{$heading}, {$name}"] = [$heading, "Greek: Native\nHindi: Basic", 'en', ['Greek', 'Hindi'], $section];
            }
        }
        $cases['Arabic CV, without AI'] = ['المهارات اللغوية', "اليونانية: اللغة الأم\nالهندية: متوسط", 'ar', ['اليونانية', 'الهندية'], null];
        $cases['Arabic CV, AI drops one'] = ['المهارات اللغوية', "اليونانية: اللغة الأم\nالهندية: متوسط", 'ar', ['اليونانية', 'الهندية'], "\n\n## اللغات\nالهندية: متوسط"];

        return $cases;
    }

    #[DataProvider('improverMixedProvider')]
    public function test_improver_restores_languages_listed_inside_a_skills_section(string $uploaded): void
    {
        $this->provider('enhanceFromAnalysis', self::BODY);
        $analysis = $this->analysis($user = User::factory()->create(), $uploaded);

        $cv = app(CvImproverApplyService::class)->apply($user, $analysis, ['language' => 'en', 'suggestion_keys' => []])['generated_cv'];

        $this->assertLanguages(['Greek', 'Hindi'], $cv);
    }

    public static function improverMixedProvider(): array
    {
        return [
            'label' => ["\n\nSkills\nPHP, SQL\nLanguages: Greek (Native), Hindi (Basic)"],
            'shared heading' => ["\n\nSkills & Languages\nPHP\nSQL\nGreek\nHindi"],
        ];
    }

    #[DataProvider('notLanguagesProvider')]
    public function test_improver_does_not_take_other_headings_for_languages(string $heading): void
    {
        $this->provider('enhanceFromAnalysis', self::BODY);
        $analysis = $this->analysis($user = User::factory()->create(), "\n\n{$heading}\nPHP: Advanced\nPython: Basic");

        $cv = app(CvImproverApplyService::class)->apply($user, $analysis, ['language' => 'en', 'suggestion_keys' => []])['generated_cv'];

        $this->assertNull($cv->form_payload['languages_input']);
        $this->assertSame([], $cv->cvDocument()->languages ?? []);
    }

    public static function notLanguagesProvider(): array
    {
        return [['Programming Languages'], ['## Programming Languages'], ['Technical Skills'], ['لغات البرمجة']];
    }
}
