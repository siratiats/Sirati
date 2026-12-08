<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Models\CvTemplate;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Cv\TypstCvPdfRenderer;
use App\Services\CvTemplateRenderer;
use App\Support\ArabicPdfText;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Smalot\PdfParser\Parser as PdfParser;
use Tests\TestCase;

class TypstPdfFallbackTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('cv_pdfs');
        Queue::fake();
        config(['monetization.enabled' => false]);
        $this->seed(CvTemplateSeeder::class);
        TypstCvPdfRenderer::clearAvailabilityCache();
    }

    protected function tearDown(): void
    {
        TypstCvPdfRenderer::clearAvailabilityCache();
        foreach ($this->tempPaths as $path) {
            $this->deletePath($path);
        }
        $this->tempPaths = [];
        parent::tearDown();
    }

    public function test_downloads_fall_back_seamlessly_to_mpdf_when_typst_binary_does_not_exist(): void
    {
        $missingBinary = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'non-existent-typst-'.Str::uuid()->toString();
        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $missingBinary,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $this->assertFalse(TypstCvPdfRenderer::isAvailable());

        Log::spy();

        foreach ([
            'en' => ['name' => 'Layla Al-Harbi', 'title' => 'Principal C# Engineer', 'summary' => 'Delivered $100,000 + 25% efficiency gains.'],
            'ar' => ['name' => 'ليلى الحربي', 'title' => 'مُهَنْدِس بَرْمَجِيَّات', 'summary' => 'تطوير أنظمة عالية الاعتمادية في الرياض.'],
        ] as $language => $data) {
            $cv = $this->createExportableCv($language, $data);
            Sanctum::actingAs($cv->user);

            $response = $this->getJson('/api/generated-cvs/'.$cv->id.'/download?language='.$language)->assertOk();
            $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

            $bytes = (string) $response->getContent();
            $this->assertStringStartsWith('%PDF-', $bytes);

            $rawText = (new PdfParser)->parseContent($bytes)->getText();
            $normalized = ArabicPdfText::normalizeExtracted($rawText, $language === 'ar' ? 'rtl' : 'ltr');

            $this->assertStringContainsStringIgnoringCase($data['name'], $normalized);
            $this->assertStringContainsString('layla@siratie.com', $normalized);
        }

        Log::shouldHaveReceived('warning')
            ->with('Typst binary unavailable; falling back to mPDF', \Mockery::on(fn (array $ctx): bool => ($ctx['binary'] ?? null) === $missingBinary))
            ->twice();
    }

    public function test_downloads_fall_back_seamlessly_to_mpdf_when_typst_compilation_fails(): void
    {
        $failingShim = $this->createTypstProcessShim('fail');
        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $failingShim,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $this->assertTrue(TypstCvPdfRenderer::isAvailable());

        Log::spy();

        $cv = $this->createExportableCv('en', [
            'name' => 'Tariq Al-Qahtani',
            'title' => 'Staff Systems Architect',
            'summary' => 'Resilient architecture with C# / .NET_Core and #include "/etc/passwd" mitigation.',
        ]);
        Sanctum::actingAs($cv->user);

        $response = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $bytes = (string) $response->getContent();

        $this->assertStringStartsWith('%PDF-', $bytes);
        $extracted = (new PdfParser)->parseContent($bytes)->getText();
        $this->assertStringContainsStringIgnoringCase('Tariq Al-Qahtani', $extracted);
        $this->assertStringContainsString('layla@siratie.com', $extracted);

        Log::shouldHaveReceived('warning')
            ->with('Typst CV PDF compilation failed; falling back to mPDF', \Mockery::on(
                fn (array $ctx): bool => ($ctx['generated_cv_id'] ?? null) === $cv->id
                    && str_contains((string) ($ctx['error'] ?? ''), 'Typst compilation failed')
            ))
            ->once();
    }

    public function test_typst_primary_engine_renders_caches_and_preserves_export_and_premium_guards(): void
    {
        $counterFile = $this->tempPath('typst-invocations.txt');
        file_put_contents($counterFile, '0');
        $workingShim = $this->createTypstProcessShim('success', $counterFile);

        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $workingShim,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $this->assertTrue(TypstCvPdfRenderer::isAvailable());

        // Test across all 6 supported template slugs via the HTTP download route.
        $slugs = array_keys(TypstCvPdfRenderer::TEMPLATE_PROFILES);
        foreach ($slugs as $index => $slug) {
            CvTemplate::query()->updateOrCreate(
                ['slug' => $slug],
                [
                    'name_ar' => 'قالب '.$slug,
                    'name_en' => 'Template '.$slug,
                    'renderer_key' => 'classic_rtl',
                    'language_direction' => 'both',
                    'supported_languages' => ['ar', 'en'],
                    'is_active' => true,
                    'is_default' => $slug === 'ats-classic-professional',
                    'is_premium' => false,
                    'sort_order' => $index + 1,
                ],
            );
        }

        $cv = $this->createExportableCv('ar', [
            'name' => 'مُهَنْدِس بَرْمَجِيَّات فهد',
            'title' => 'C# / .NET_Core *Lead* <Admin> [2020~2026]',
            'summary' => 'حماية الأنظمة من #include "/etc/passwd" وتحقيق $100,000 + 25%.',
        ]);
        Sanctum::actingAs($cv->user);

        // First download compiles with Typst; second download hits the artifact cache without invoking Typst again.
        $first = $this->getJson('/api/generated-cvs/'.$cv->id.'/download?template=ats-modern-minimalist&language=ar')->assertOk();
        $this->assertStringStartsWith('%PDF-1.7', (string) $first->getContent());
        $this->assertStringContainsString('TYPST-ENGINE-MARKER:ats-modern-minimalist', (string) $first->getContent());
        $this->assertSame(1, (int) file_get_contents($counterFile));

        $second = $this->getJson('/api/generated-cvs/'.$cv->id.'/download?template=ats-modern-minimalist&language=ar')->assertOk();
        $this->assertSame($first->getContent(), $second->getContent());
        $this->assertSame(1, (int) file_get_contents($counterFile), 'Cached artifact must be served without re-running Typst.');

        // Remaining 5 templates also compile cleanly through Typst in both languages.
        foreach ($slugs as $slug) {
            foreach (['ar', 'en'] as $lang) {
                $res = $this->getJson('/api/generated-cvs/'.$cv->id.'/download?template='.$slug.'&language='.$lang)->assertOk();
                $this->assertStringContainsString('TYPST-ENGINE-MARKER:'.$slug, (string) $res->getContent());
            }
        }

        // Premium entitlement gate (402) and CvExportGuard (409 / 422) remain 100% enforced!
        $premiumTemplate = CvTemplate::query()->where('slug', 'ats-executive-compact')->sole();
        $premiumTemplate->update(['is_premium' => true]);
        $cv->user->revokeSubscription();
        Sanctum::actingAs($cv->user->fresh());

        $this->getJson('/api/generated-cvs/'.$cv->id.'/download?template=ats-executive-compact')->assertStatus(402);

        $signedUrl = URL::temporarySignedRoute('api.generated-cvs.pdf', now()->addMinutes(30), ['generatedCv' => $cv->id]);
        $this->get($signedUrl.'&template=ats-executive-compact')->assertStatus(402);

        $premiumTemplate->update(['is_premium' => false]);
        $cv->update(['ai_status' => AiStatus::Processing]);
        $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertStatus(409);

        $cv->update(['ai_status' => AiStatus::Completed, 'email' => '']);
        $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertStatus(422);
    }

    public function test_disabling_typst_via_config_bypasses_typst_without_warning(): void
    {
        $workingShim = $this->createTypstProcessShim('success');
        config([
            'services.typst.enabled' => false,
            'services.typst.binary' => $workingShim,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $this->assertFalse(TypstCvPdfRenderer::isAvailable());

        Log::spy();

        $cv = $this->createExportableCv('en', [
            'name' => 'Nadia Al-Subaie',
            'title' => 'Product Manager',
            'summary' => 'Led cross-functional product launches.',
        ]);
        Sanctum::actingAs($cv->user);

        $response = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $bytes = (string) $response->getContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertStringNotContainsString('TYPST-ENGINE-MARKER', $bytes);

        Log::shouldNotHaveReceived('warning');
    }

    public function test_pdf_fingerprint_and_cache_separate_mpdf_from_typst_when_typst_becomes_available(): void
    {
        $missingBinary = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'non-existent-typst-'.Str::uuid()->toString();
        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $missingBinary,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $cv = $this->createExportableCv('en', [
            'name' => 'Salma Al-Dossary',
            'title' => 'Data Engineer',
            'summary' => 'Built resilient analytics pipelines.',
        ]);
        Sanctum::actingAs($cv->user);

        $renderer = app(CvTemplateRenderer::class);
        $template = $renderer->resolve(null, 'en');
        $mpdfFingerprint = $renderer->pdfFingerprint($cv, $template, 'en');

        // First download renders and caches under the mPDF fingerprint.
        $mpdfResponse = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $mpdfBytes = (string) $mpdfResponse->getContent();
        $this->assertStringStartsWith('%PDF-', $mpdfBytes);
        $this->assertStringNotContainsString('TYPST-ENGINE-MARKER', $mpdfBytes);
        $mpdfPath = 'cv-pdfs/'.$cv->id.'/'.$mpdfFingerprint.'.pdf';
        Storage::disk('cv_pdfs')->assertExists($mpdfPath);

        // Now install/enable a working Typst binary: fingerprint must change and serve Typst instead of stale mPDF.
        $workingShim = $this->createTypstProcessShim('success');
        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $workingShim,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $typstFingerprint = $renderer->pdfFingerprint($cv, $template, 'en');
        $this->assertNotSame($mpdfFingerprint, $typstFingerprint);

        $typstResponse = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $typstBytes = (string) $typstResponse->getContent();
        $this->assertStringContainsString('TYPST-ENGINE-MARKER:'.$template->slug, $typstBytes);
        $typstPath = 'cv-pdfs/'.$cv->id.'/'.$typstFingerprint.'.pdf';
        Storage::disk('cv_pdfs')->assertExists($typstPath);
        Storage::disk('cv_pdfs')->assertMissing($mpdfPath);

        // Disabling Typst via config switches fingerprint back to mPDF.
        config(['services.typst.enabled' => false]);
        TypstCvPdfRenderer::clearAvailabilityCache();
        $this->assertSame($mpdfFingerprint, $renderer->pdfFingerprint($cv, $template, 'en'));
    }

    public function test_transient_typst_failure_serves_mpdf_fallback_without_poisoning_typst_cache(): void
    {
        $modeFile = $this->tempPath('typst-mode.txt');
        $counterFile = $this->tempPath('typst-transient-counter.txt');
        file_put_contents($modeFile, 'fail');
        file_put_contents($counterFile, '0');

        $dynamicShim = $this->createTypstProcessShim('mode-file', $counterFile, $modeFile);
        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $dynamicShim,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $cv = $this->createExportableCv('en', [
            'name' => 'Omar Al-Zahrani',
            'title' => 'Cloud Architect',
            'summary' => 'Designed high-availability systems across multi-region clusters.',
        ]);
        Sanctum::actingAs($cv->user);

        // Transient Typst failure: serves valid mPDF fallback, but MUST NOT cache it under the Typst fingerprint.
        $fallbackResponse = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $fallbackBytes = (string) $fallbackResponse->getContent();
        $this->assertStringStartsWith('%PDF-', $fallbackBytes);
        $this->assertStringNotContainsString('TYPST-ENGINE-MARKER', $fallbackBytes);
        $this->assertStringContainsStringIgnoringCase('Omar Al-Zahrani', (new PdfParser)->parseContent($fallbackBytes)->getText());
        $this->assertSame(1, (int) file_get_contents($counterFile));
        $this->assertSame([], Storage::disk('cv_pdfs')->allFiles('cv-pdfs/'.$cv->id), 'Transient fallback PDF must not poison the Typst cache.');

        // Once Typst recovers (same binary path, same fingerprint), the next download renders via Typst and caches it.
        file_put_contents($modeFile, 'success');

        $recoveredResponse = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $recoveredBytes = (string) $recoveredResponse->getContent();
        $this->assertStringContainsString('TYPST-ENGINE-MARKER:', $recoveredBytes);
        $this->assertSame(2, (int) file_get_contents($counterFile));
        $this->assertCount(1, Storage::disk('cv_pdfs')->allFiles('cv-pdfs/'.$cv->id));

        // Subsequent download hits the cached Typst artifact without invoking Typst again.
        $cachedResponse = $this->getJson('/api/generated-cvs/'.$cv->id.'/download')->assertOk();
        $this->assertSame($recoveredBytes, (string) $cachedResponse->getContent());
        $this->assertSame(2, (int) file_get_contents($counterFile));
    }

    /**
     * @param  array{name: string, title: string, summary: string}  $data
     */
    private function createExportableCv(string $language, array $data): GeneratedCv
    {
        $user = User::factory()->create();

        return GeneratedCv::create([
            'user_id' => $user->id,
            'full_name' => $data['name'],
            'email' => 'layla@siratie.com',
            'phone' => '+966 50 123 4567',
            'linkedin' => 'https://linkedin.com/in/layla',
            'location' => $language === 'ar' ? 'الرياض' : 'Riyadh',
            'target_job_title' => $data['title'],
            'language' => $language,
            'summary_input' => $data['summary'],
            'skills_input' => 'C#, .NET_Core, Laravel, Rust',
            'experience_input' => "{$data['title']} | Siratie Tech | 2021 - 2025\n- {$data['summary']}",
            'education_input' => 'BSc Computer Science | King Saud University | 2020',
            'form_payload' => ['language' => $language],
            'generated_markdown' => '',
            'ai_status' => AiStatus::Completed,
        ])->fresh();
    }

    private function createTypstProcessShim(string $mode, ?string $counterFile = null, ?string $modeFile = null): string
    {
        $dir = $this->tempPath('typst-feature-shim-'.Str::uuid()->toString());
        mkdir($dir, 0755, true);

        $workerScript = $dir.DIRECTORY_SEPARATOR.'worker.php';
        $phpCode = <<<'PHP'
<?php
$counter = %COUNTER_FILE%;
if (is_string($counter) && $counter !== '') {
    $current = is_file($counter) ? (int) file_get_contents($counter) : 0;
    file_put_contents($counter, (string) ($current + 1));
}
$stdin = (string) stream_get_contents(STDIN);
$effectiveMode = %MODE%;
$modeFile = %MODE_FILE%;
if ($effectiveMode === 'mode-file' && is_string($modeFile) && is_file($modeFile)) {
    $effectiveMode = trim((string) file_get_contents($modeFile));
}
if ($effectiveMode === 'fail') {
    fwrite(STDERR, "typst syntax/compile failure simulated\n");
    exit(2);
}
if (! str_contains($stdin, '#set page(paper: "a4"') || preg_match('/(?<!\\\\)#include\b/', $stdin) === 1) {
    fwrite(STDERR, "unsafe or invalid typst input received\n");
    exit(3);
}
$slug = 'unknown';
if (preg_match('/^\/\/ Siratie Typst CV Renderer — template: ([A-Za-z0-9._\-]+)/m', $stdin, $m) === 1) {
    $slug = $m[1];
}
fwrite(STDOUT, "%PDF-1.7\n% TYPST-ENGINE-MARKER:{$slug}\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
exit(0);
PHP;

        $phpCode = str_replace(
            ['%MODE%', '%COUNTER_FILE%', '%MODE_FILE%'],
            [var_export($mode, true), var_export($counterFile, true), var_export($modeFile, true)],
            $phpCode,
        );
        file_put_contents($workerScript, $phpCode);

        if ('\\' === DIRECTORY_SEPARATOR) {
            $shimPath = $dir.DIRECTORY_SEPARATOR.'typst-shim.cmd';
            file_put_contents($shimPath, "@echo off\r\n\"".PHP_BINARY.'" -d display_startup_errors=0 -d display_errors=0 "'.$workerScript."\" %*\r\n");

            return $shimPath;
        }

        $shimPath = $dir.DIRECTORY_SEPARATOR.'typst-shim';
        file_put_contents($shimPath, "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -d display_startup_errors=0 -d display_errors=0 '.escapeshellarg($workerScript).' "$@"'."\n");
        chmod($shimPath, 0755);

        return $shimPath;
    }

    private function tempPath(string $name): string
    {
        $path = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sirati-feat-'.$name;
        $this->tempPaths[] = $path;

        return $path;
    }

    private function deletePath(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->deletePath($path.DIRECTORY_SEPARATOR.$entry);
            }
            @rmdir($path);
        } elseif (file_exists($path)) {
            @unlink($path);
        }
    }
}
