<?php

namespace Tests\Feature;

use App\Enums\AiStatus;
use App\Jobs\GenerateCvContentJob;
use App\Jobs\RenderCvPdfJob;
use App\Models\CvTemplate;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Cv\CvMarkdownRenderer;
use App\Services\Cv\TypstCvPdfRenderer;
use App\Services\CvTemplateRenderer;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Mpdf\Mpdf;
use Mpdf\MpdfException;
use Tests\TestCase;

class PdfSecurityAndSpeedTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_download_response_sets_security_headers_and_rfc5987_disposition(): void
    {
        $cases = [
            'arabic' => ['language' => 'ar', 'full_name' => 'أحمد محمد العتيبي', 'expect_utf8_star' => true],
            'latin' => ['language' => 'en', 'full_name' => 'Sarah Al-Mansour', 'expect_utf8_star' => false],
            'adversarial' => ['language' => 'en', 'full_name' => "../../etc/passwd\r\n\u{202E}:*?\"<>|Bob", 'expect_utf8_star' => false],
            'long_arabic' => ['language' => 'ar', 'full_name' => str_repeat('عبدالرحمن ', 25), 'expect_utf8_star' => true],
        ];

        foreach ($cases as $label => $case) {
            $cv = $this->createCv([
                'language' => $case['language'],
                'full_name' => $case['full_name'],
            ]);

            Sanctum::actingAs($cv->user);
            $apiResponse = $this->get('/api/generated-cvs/'.$cv->id.'/download')->assertOk();

            $signedUrl = URL::temporarySignedRoute('api.generated-cvs.pdf', now()->addHour(), ['generatedCv' => $cv->id]);
            $signedResponse = $this->get($signedUrl)->assertOk();

            foreach ([$apiResponse, $signedResponse] as $response) {
                $this->assertSame('application/pdf', $response->headers->get('Content-Type'), $label);
                $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $label);

                $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
                $this->assertStringContainsString('private', $cacheControl, $label);
                $this->assertStringContainsString('no-store', $cacheControl, $label);

                $disposition = (string) $response->headers->get('Content-Disposition');
                $this->assertStringStartsWith('attachment;', $disposition, $label);
                $this->assertStringNotContainsString("\r", $disposition, $label);
                $this->assertStringNotContainsString("\n", $disposition, $label);
                $this->assertStringNotContainsString('..', $disposition, $label);
                $this->assertMatchesRegularExpression('/filename="?sirati-cv-[a-z0-9-]+-'.$cv->id.'\.pdf"?/', $disposition, $label);

                if ($case['expect_utf8_star']) {
                    $this->assertMatchesRegularExpression("/filename\\*=utf-8''([^;]+)/i", $disposition, $label);
                    preg_match("/filename\\*=utf-8''([^;]+)/i", $disposition, $matches);
                    $decoded = rawurldecode($matches[1]);
                    $this->assertTrue(mb_check_encoding($decoded, 'UTF-8'), $label.': decoded UTF-8 filename must be valid');
                    $this->assertStringEndsWith('-'.$cv->id.'.pdf', $decoded, $label);
                    $this->assertLessThanOrEqual(200, strlen($decoded), $label.': UTF-8 filename must stay bounded');
                }
            }
        }
    }

    public function test_pdf_rate_limiter_throttles_authenticated_users_independently_on_download_and_preview(): void
    {
        $cvA = $this->createCv();
        $cvB = $this->createCv();

        RateLimiter::clear('pdf:user:'.$cvA->user->id);
        RateLimiter::clear('pdf:user:'.$cvB->user->id);

        // Prime cached PDF for fast loop.
        Sanctum::actingAs($cvA->user);
        $this->get('/api/generated-cvs/'.$cvA->id.'/download')->assertOk();

        // 19 more hits across download + preview -> total 20 allowed in 1 minute.
        for ($i = 0; $i < 10; $i++) {
            $this->get('/api/generated-cvs/'.$cvA->id.'/download')->assertOk();
        }
        for ($i = 0; $i < 9; $i++) {
            $this->getJson('/api/generated-cvs/'.$cvA->id.'/preview')->assertOk();
        }

        // 21st request for User A must be throttled with 429.
        $this->get('/api/generated-cvs/'.$cvA->id.'/download')->assertStatus(429);
        $this->getJson('/api/generated-cvs/'.$cvA->id.'/preview')->assertStatus(429);

        // User B on the exact same IP is NOT throttled.
        Sanctum::actingAs($cvB->user);
        $this->get('/api/generated-cvs/'.$cvB->id.'/download')->assertOk();
    }

    public function test_pdf_rate_limiter_keys_public_signed_routes_by_cv_id_and_ip(): void
    {
        $cvA = $this->createCv();
        $cvB = $this->createCv();

        $urlA = URL::temporarySignedRoute('api.generated-cvs.pdf', now()->addHour(), ['generatedCv' => $cvA->id]);
        $urlB = URL::temporarySignedRoute('api.generated-cvs.pdf', now()->addHour(), ['generatedCv' => $cvB->id]);

        for ($i = 0; $i < 20; $i++) {
            $this->get($urlA)->assertOk();
        }

        // 21st request from the same IP is throttled (prevents probing arbitrary CV IDs from one IP).
        $this->get($urlA)->assertStatus(429);
        $this->get($urlB)->assertStatus(429);

        // Request from a different IP is still allowed.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
            ->get($urlB)
            ->assertOk();
    }

    public function test_pdf_fingerprint_handles_empty_string_avatar_path_without_500(): void
    {
        $cv = $this->createCv();
        $cv->user->forceFill(['avatar_path' => ''])->save();
        $renderer = app(CvTemplateRenderer::class);
        $template = $renderer->resolve(null, 'en');

        $fingerprint = $renderer->pdfFingerprint($cv->fresh('user'), $template, 'en');
        $this->assertNotEmpty($fingerprint);
    }

    public function test_pdf_fingerprint_ignores_profile_avatar_changes(): void
    {
        $cv = $this->createCv();
        $renderer = app(CvTemplateRenderer::class);
        $template = $renderer->resolve(null, 'en');

        $withoutAvatar = $renderer->pdfFingerprint($cv, $template, 'en');

        $disk = Storage::disk('public');
        $disk->put('avatars/user-1.jpg', str_repeat('a', 64));
        $cv->user->forceFill(['avatar_path' => 'avatars/user-1.jpg'])->save();
        $cv = $cv->fresh();

        $fp1 = $renderer->pdfFingerprint($cv, $template, 'en');
        $this->assertSame($withoutAvatar, $fp1, 'Account profile avatars must not affect ATS CV PDF fingerprints.');
    }

    public function test_typst_render_skips_view_model_and_mpdf_fallback_lazily_builds_it(): void
    {
        $cv = $this->createCv();
        $template = app(CvTemplateRenderer::class)->resolve(null, 'en');

        $fakeTypst = new class extends TypstCvPdfRenderer
        {
            public static bool $available = true;

            public bool $shouldFail = false;

            public ?string $lastAvatarPath = null;

            public static function isAvailable(): bool
            {
                return self::$available;
            }

            public function renderPdf(
                \App\Cv\ResolvedCvDocument $document,
                string|CvTemplate $template = 'ats-classic-professional',
                ?string $language = null,
                bool $watermark = false,
                ?array $arrangedSections = null,
                ?string $avatarPath = null,
            ): string {
                $this->lastAvatarPath = $avatarPath;
                if ($this->shouldFail) {
                    throw new \RuntimeException('Simulated Typst failure');
                }

                return "%PDF-1.4\n% Fake Typst PDF\n";
            }
        };

        $countingRenderer = new class(app(CvMarkdownRenderer::class), null, $fakeTypst) extends CvTemplateRenderer
        {
            public int $viewModelCalls = 0;

            public function viewModel(
                GeneratedCv $generatedCv,
                CvTemplate $template,
                bool $watermark = false,
                ?string $languageOverride = null,
                bool $forExport = false,
            ): array {
                $this->viewModelCalls++;

                return parent::viewModel($generatedCv, $template, $watermark, $languageOverride, $forExport);
            }
        };

        config(['services.typst.enabled' => true]);

        // Path 1: Typst succeeds -> viewModel() must NOT be called at all, and avatarPath is forwarded.
        Storage::disk('public')->put('avatars/typst-test.jpg', "\xFF\xD8\xFF\xE0fakejpeg");
        $cv->user->forceFill(['avatar_path' => 'avatars/typst-test.jpg'])->save();
        $cv = $cv->fresh();

        $fakeTypst->shouldFail = false;
        $bytes = $countingRenderer->renderPdfBlob($cv, $template, 'en');
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(0, $countingRenderer->viewModelCalls, 'Typst path must not build HTML viewModel.');
        $this->assertNull($fakeTypst->lastAvatarPath, 'ATS CV PDFs must not pass account profile avatars to Typst.');

        // Path 2: Typst fails -> falls back to mPDF and lazily builds viewModel() once.
        $cv2 = $this->createCv(['full_name' => 'Fallback Candidate']);
        $fakeTypst->shouldFail = true;
        $fallbackBytes = $countingRenderer->renderPdfBlob($cv2, $template, 'en');
        $this->assertStringStartsWith('%PDF-', $fallbackBytes);
        $this->assertSame(1, $countingRenderer->viewModelCalls, 'mPDF fallback must lazily build viewModel once.');
    }

    public function test_cache_lock_timeout_returns_http_503_with_retry_after_header(): void
    {
        $cv = $this->createCv();
        Sanctum::actingAs($cv->user);

        $lock = \Mockery::mock(Lock::class);
        $lock->shouldReceive('block')
            ->once()
            ->with(15, \Mockery::type(\Closure::class))
            ->andThrow(new LockTimeoutException('Lock timed out'));

        Cache::shouldReceive('lock')
            ->once()
            ->withArgs(fn (string $key, int $seconds): bool => str_starts_with($key, 'cv-pdf:'.$cv->id.':') && $seconds === 60)
            ->andReturn($lock);

        $response = $this->getJson('/api/generated-cvs/'.$cv->id.'/download');

        $response->assertStatus(503);
        $this->assertSame('5', (string) $response->headers->get('Retry-After'));
    }

    public function test_mpdf_renders_large_avatar_over_1mb_without_pcre_backtrack_limit_error(): void
    {
        config(['services.typst.enabled' => false]);

        $cv = $this->createCv();
        // Uncompressed 700x700 PNG (~1.4 MB raw -> ~1.9 MB base64, exceeding PHP's
        // default 1,000,000 pcre.backtrack_limit if left inline as a data URI in mPDF).
        $big = imagecreatetruecolor(700, 700);
        for ($y = 0; $y < 700; $y += 2) {
            for ($x = 0; $x < 700; $x += 2) {
                $color = imagecolorallocate($big, ($x * 13 + $y * 7) % 256, ($x * 5 + $y * 19) % 256, ($x * 23 + $y * 11) % 256);
                imagesetpixel($big, $x, $y, $color);
            }
        }
        ob_start();
        imagepng($big, null, 0);
        $largePng = (string) ob_get_clean();
        imagedestroy($big);

        $this->assertGreaterThan(1_000_000, strlen($largePng), 'Test fixture PNG must exceed 1 MB.');

        Storage::disk('public')->put('avatars/large-avatar.png', $largePng);
        $cv->user->forceFill(['avatar_path' => 'avatars/large-avatar.png'])->save();

        $renderer = app(CvTemplateRenderer::class);
        $template = $renderer->resolve(null, 'en');
        $pdf = $renderer->renderPdfBlob($cv->fresh('user'), $template, 'en');

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringNotContainsString('/Subtype /Image', $pdf);
        $this->assertGreaterThan(5_000, strlen($pdf));
    }

    public function test_mpdf_renders_150kb_mixed_arabic_english_emoji_and_unclosed_html_cv(): void
    {
        config(['services.typst.enabled' => false]);

        $entryBlock = "- قيادة تطوير الأنظمة الخلفية عالية التوافر في الرياض 🚀 مع فرق متعددة التخصصات 💼 وتحسين زمن الاستجابة بنسبة 45% باستخدام Laravel و Redis و MySQL 8 📊.\n"
            ."- Led distributed backend architecture & cloud reliability initiatives (PHP 8.3, PostgreSQL, Kubernetes) — reduced p99 latency by 38% across 12 microservices.\n";
        $repeated = str_repeat($entryBlock, 460);
        $markdown = "## الخبرات العملية / Experience\n\n"
            ."<b>مهندس برمجيات أول — Senior Software Engineer 🚀\n\n"
            .$repeated
            ."\n## المهارات\n\nPHP, Laravel, Redis, MySQL, Arabic RTL, System Design 💼";

        $this->assertGreaterThanOrEqual(150_000, strlen($markdown), 'Stress CV fixture must be at least 150 KB.');

        $cv = $this->createCv([
            'language' => 'ar',
            'full_name' => 'خالد عبدالله الحربي',
            'target_job_title' => 'مهندس برمجيات أول',
            'generated_markdown' => $markdown,
        ]);

        $renderer = app(CvTemplateRenderer::class);
        $template = $renderer->resolve(null, 'ar');
        $pdf = $renderer->renderPdfBlob($cv, $template, 'ar');

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(10_000, strlen($pdf));
    }

    public function test_mpdf_exception_maps_to_http_503_with_retry_after_header(): void
    {
        config(['services.typst.enabled' => false]);
        Log::spy();

        $cv = $this->createCv();
        Sanctum::actingAs($cv->user);

        $failingRenderer = new class(app(CvMarkdownRenderer::class)) extends CvTemplateRenderer
        {
            protected function createMpdf(array $config): Mpdf
            {
                return new class($config) extends Mpdf
                {
                    public function WriteHTML($html, $mode = 0, $init = true, $close = true)
                    {
                        throw new MpdfException('Simulated mPDF parser crash');
                    }
                };
            }
        };

        $this->app->instance(CvTemplateRenderer::class, $failingRenderer);

        $response = $this->getJson('/api/generated-cvs/'.$cv->id.'/download');

        $response->assertStatus(503);
        $this->assertSame('5', (string) $response->headers->get('Retry-After'));

        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context): bool => $message === 'pdf.mpdf_failed'
                && ($context['generated_cv_id'] ?? null) === $cv->id
                && str_contains((string) ($context['error'] ?? ''), 'Simulated mPDF parser crash'))
            ->once();
    }

    public function test_pdf_and_ai_jobs_route_to_dedicated_queues_by_default(): void
    {
        $pdfJob = new RenderCvPdfJob(1, 'fp-test');
        $aiJob = new GenerateCvContentJob(2);

        $this->assertSame('pdf', $pdfJob->queue);
        $this->assertSame('ai', $aiJob->queue);
    }

    private function createCv(array $overrides = []): GeneratedCv
    {
        return GeneratedCv::create(array_replace([
            'user_id' => User::factory()->create()->id,
            'full_name' => 'Maya Noor',
            'email' => 'maya@example.test',
            'phone' => '+966500000000',
            'target_job_title' => 'Software Engineer',
            'language' => 'en',
            'summary_input' => 'Builds reliable backend systems.',
            'skills_input' => 'PHP, Laravel, PostgreSQL',
            'experience_input' => "Engineer, Example Co, 2020 - 2024\n- Built reliable APIs.",
            'education_input' => 'BSc Computer Science',
            'form_payload' => [],
            'generated_markdown' => "## Skills\n\nPHP, Laravel",
            'ai_status' => AiStatus::Completed,
        ], $overrides))->fresh();
    }
}
