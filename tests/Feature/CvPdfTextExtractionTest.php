<?php

namespace Tests\Feature;

use App\Models\AiCallLog;
use App\Models\User;
use App\Services\Ai\AiCallContext;
use App\Services\CvTextExtractor;
use App\Services\I18n\ServerText;
use App\Services\Pdf\GeminiPdfExtractor;
use App\Services\Pdf\PdftotextExtractor;
use App\Support\ArabicPdfText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

class CvPdfTextExtractionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pdf.pdftotext_binary' => '',
            'services.pdf.gemini_fallback_enabled' => true,
            'services.pdf.gemini_timeout' => 15,
            'services.pdf.gemini_max_bytes' => 6 * 1024 * 1024,
            'gemini.api_key' => 'AIza-test-pdf-key',
            'gemini.model' => 'gemini-2.5-flash',
            'gemini.base_url' => '',
            'gemini.connect_timeout' => 5,
        ]);
    }

    public function test_tier1_pdftotext_succeeds_with_at_least_80_chars_and_sends_no_http(): void
    {
        Http::fake();

        $random = new Randomizer(new Mt19937(101));
        $roles = ['Backend Engineer', 'Data Analyst', 'Product Manager', 'DevOps Specialist'];
        $skills = ['Laravel', 'PostgreSQL', 'Docker', 'Kubernetes', 'TypeScript', 'Redis'];

        for ($sample = 0; $sample < 5; $sample++) {
            $role = $roles[$random->getInt(0, count($roles) - 1)];
            $skillA = $skills[$random->getInt(0, count($skills) - 1)];
            $skillB = $skills[$random->getInt(0, count($skills) - 1)];
            $years = $random->getInt(2, 12);

            $rawExtracted = "  \u{200F}Candidate #{$sample} — {$role} with {$years} years building {$skillA} and {$skillB} systems in Riyadh.\u{202C}  ";
            $expected = trim(ArabicPdfText::normalizeExtracted($rawExtracted));
            $this->assertGreaterThanOrEqual(80, mb_strlen($expected));

            $pdftotext = $this->fakePdftotext($rawExtracted);
            $gemini = $this->createMock(GeminiPdfExtractor::class);
            $gemini->expects($this->never())->method('extract');

            $extractor = new CvTextExtractor($pdftotext, $gemini);
            $file = UploadedFile::fake()->createWithContent("cv-{$sample}.pdf", "%PDF-1.4\n%corrupt-if-parsed-by-tier2");
            $request = $this->makeUploadRequest($file);

            $result = $extractor->extract($request);

            $this->assertSame($expected, $result['text']);
            $this->assertSame("cv-{$sample}.pdf", $result['filename']);
            $this->assertSame('upload', $result['input_method']);
        }

        Http::assertNothingSent();
    }

    public function test_tier1_null_falls_back_to_tier2_smalot_parser_on_valid_pdf_without_http(): void
    {
        Http::fake();

        $random = new Randomizer(new Mt19937(202));
        for ($sample = 0; $sample < 4; $sample++) {
            $token = bin2hex($random->getBytes(6));
            $cvBody = "Noura Al-Harbi ({$token}) - Senior Software Engineer with 6 years in Laravel, MySQL, Redis, and cloud APIs.";
            $this->assertGreaterThanOrEqual(80, mb_strlen($cvBody));

            $pdfBytes = $this->buildMinimalPdf($cvBody);
            $file = UploadedFile::fake()->createWithContent("valid-{$sample}.pdf", $pdfBytes);

            $pdftotext = $this->fakePdftotext(null);
            $gemini = $this->createMock(GeminiPdfExtractor::class);
            $gemini->expects($this->never())->method('extract');

            $extractor = new CvTextExtractor($pdftotext, $gemini);
            $result = $extractor->extract($this->makeUploadRequest($file));

            $this->assertStringContainsString($token, $result['text']);
            $this->assertStringContainsString('Senior Software Engineer', $result['text']);
            $this->assertGreaterThanOrEqual(80, mb_strlen($result['text']));
            $this->assertSame('upload', $result['input_method']);
        }

        Http::assertNothingSent();
    }

    public function test_tier1_null_and_tier2_exception_on_corrupt_pdf_falls_back_to_tier3_gemini(): void
    {
        $corruptBytes = "%PDF-1.4\n%corrupt-stream-without-xref-or-objects\n\x00\xFF\xFE";
        $geminiReturned = "\u{FE8D}\u{FEDF}\u{FEA7}\u{FE92}\u{FEAE}\u{FE93} Senior Laravel & Flutter Engineer in Riyadh with 7 years of experience building scalable APIs and mobile apps.";

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => $geminiReturned,
                        ]],
                    ],
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 320,
                    'candidatesTokenCount' => 48,
                    'cachedContentTokenCount' => 10,
                ],
            ], 200),
        ]);

        $extractor = new CvTextExtractor(
            $this->fakePdftotext(null),
            app(GeminiPdfExtractor::class),
        );

        $file = UploadedFile::fake()->createWithContent('corrupt.pdf', $corruptBytes);
        $result = $extractor->extract($this->makeUploadRequest($file));

        Http::assertSent(function ($request) use ($corruptBytes) {
            $payload = $request->data();

            return str_contains($request->url(), 'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent')
                && $request->hasHeader('x-goog-api-key', 'AIza-test-pdf-key')
                && data_get($payload, 'contents.0.parts.0.inline_data.mime_type') === 'application/pdf'
                && data_get($payload, 'contents.0.parts.0.inline_data.data') === base64_encode($corruptBytes);
        });

        $this->assertDatabaseHas('ai_call_logs', [
            'provider' => 'gemini',
            'model' => 'gemini-2.5-flash',
            'operation' => 'pdf_extract',
            'input_tokens' => 320,
            'output_tokens' => 48,
            'cached_tokens' => 10,
        ]);

        $log = AiCallLog::query()->where('operation', 'pdf_extract')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('الخبرة', $result['text']);
        $this->assertStringContainsString('Senior Laravel & Flutter Engineer', $result['text']);
        $this->assertDoesNotMatchRegularExpression('/[\x{FE70}-\x{FEFF}]/u', $result['text']);
    }

    public function test_short_text_from_tier1_and_tier2_escalates_to_tier3_and_preserves_longest_partial_text(): void
    {
        $shortWatermarkPdf = $this->buildMinimalPdf('CONFIDENTIAL');
        $fullGeminiText = 'Faisal Al-Qahtani — Cloud Architect with 9 years designing AWS, Terraform, Kubernetes, and Laravel enterprise platforms.';

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [[
                            'text' => $fullGeminiText,
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $extractor = new CvTextExtractor(
            $this->fakePdftotext('Scanned Watermark Header'),
            app(GeminiPdfExtractor::class),
        );

        $file = UploadedFile::fake()->createWithContent('watermark.pdf', $shortWatermarkPdf);
        $result = $extractor->extract($this->makeUploadRequest($file));

        $this->assertSame($fullGeminiText, $result['text']);
        Http::assertSentCount(1);

        // Short partial PDF layers (< MIN_LENGTH) degrade cleanly with ValidationException when Tier 3 returns null,
        // even when pasted resume_text is present.
        $tier1ShortPartial = 'Partial Header Name Riyadh';
        $shortMixedExtractor = new CvTextExtractor(
            $this->fakePdftotext($tier1ShortPartial),
            $this->fakeGemini(null),
        );

        $shortMixedRequest = Request::create('/analyze', 'POST', [
            'resume_text' => str_repeat('Experience in PHP and Laravel backend systems. ', 2),
        ], [], [
            'resume_file' => UploadedFile::fake()->createWithContent('partial.pdf', $shortWatermarkPdf),
        ]);

        try {
            $shortMixedExtractor->extract($shortMixedRequest);
            $this->fail('Expected ValidationException when PDF layers only contain short/unreadable text.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('resume_file', $e->errors());
            $this->assertSame([ServerText::t('serverCvPdfUnreadable')], $e->errors()['resume_file']);
        }

        // Readable PDF text (>= MIN_LENGTH compact chars) combines with pasted resume_text as 'mixed'.
        $tier1Readable = 'Partial Header Name Riyadh — Senior Software Engineer with Laravel, PostgreSQL, Redis, and cloud experience.';
        $mixedExtractor = new CvTextExtractor(
            $this->fakePdftotext($tier1Readable),
            $this->fakeGemini(null),
        );

        $mixedRequest = Request::create('/analyze', 'POST', [
            'resume_text' => str_repeat('Experience in PHP and Laravel backend systems. ', 2),
        ], [], [
            'resume_file' => UploadedFile::fake()->createWithContent('partial.pdf', $shortWatermarkPdf),
        ]);

        $mixedResult = $mixedExtractor->extract($mixedRequest);
        $this->assertSame('mixed', $mixedResult['input_method']);
        $this->assertStringContainsString($tier1Readable, $mixedResult['text']);
    }

    public function test_all_three_tiers_failing_throws_validation_exception_and_returns_422_on_endpoints(): void
    {
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'upstream error']], 503),
        ]);

        $corruptBytes = "%PDF-1.4\n%%unreadable-empty-corrupt-payload";

        $extractor = new CvTextExtractor(
            $this->fakePdftotext(null),
            app(GeminiPdfExtractor::class),
        );

        try {
            $extractor->extract($this->makeUploadRequest(
                UploadedFile::fake()->createWithContent('broken.pdf', $corruptBytes)
            ));
            $this->fail('Expected ValidationException when all 3 extraction tiers fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('resume_file', $e->errors());
            $this->assertSame([ServerText::t('serverCvPdfUnreadable')], $e->errors()['resume_file']);
        }

        // Bind failing Tier 1 + real Tier 3 (returning 503) in the container for HTTP endpoint checks.
        $this->app->instance(PdftotextExtractor::class, $this->fakePdftotext(null));

        // Assert directly via container binding: guest `/analyze` must send 0 Gemini calls,
        // while authenticated `/api/cv-analyses` triggers exactly 1 Gemini fallback call.
        $countBeforeEndpoints = count(Http::recorded());

        $webFile = UploadedFile::fake()->createWithContent('broken.pdf', $corruptBytes);
        $this->postJson('/analyze', [
            'target_job_title' => 'Backend Engineer',
            'resume_file' => $webFile,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resume_file']);

        $this->assertCount($countBeforeEndpoints, Http::recorded());

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $apiFile = UploadedFile::fake()->createWithContent('broken-api.pdf', $corruptBytes);
        $this->postJson('/api/cv-analyses', [
            'target_job_title' => 'Backend Engineer',
            'resume_file' => $apiFile,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['resume_file']);

        $this->assertCount($countBeforeEndpoints + 1, Http::recorded());
    }

    public function test_gemini_pdf_extractor_skips_http_when_disabled_unconfigured_or_oversized(): void
    {
        Http::fake();

        $tmpPath = tempnam(sys_get_temp_dir(), 'sirati_pdf_');
        $this->assertNotFalse($tmpPath);

        try {
            $payload = str_repeat('A', 256);
            file_put_contents($tmpPath, $payload);
            $size = filesize($tmpPath);
            $this->assertSame(256, $size);

            $gemini = app(GeminiPdfExtractor::class);

            // 1. Disabled via config flag
            config([
                'services.pdf.gemini_fallback_enabled' => false,
                'gemini.api_key' => 'AIza-test-pdf-key',
                'services.pdf.gemini_max_bytes' => 1024,
            ]);
            $this->assertNull($gemini->extract($tmpPath));

            // 2. Empty API key
            config([
                'services.pdf.gemini_fallback_enabled' => true,
                'gemini.api_key' => '   ',
                'services.pdf.gemini_max_bytes' => 1024,
            ]);
            $this->assertNull($gemini->extract($tmpPath));

            // 3. File strictly exceeds gemini_max_bytes (boundary: max = size - 1)
            config([
                'services.pdf.gemini_fallback_enabled' => true,
                'gemini.api_key' => 'AIza-test-pdf-key',
                'services.pdf.gemini_max_bytes' => $size - 1,
            ]);
            $this->assertNull($gemini->extract($tmpPath));

            Http::assertNothingSent();
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_extensionless_pdf_upload_routes_to_pdf_extraction_instead_of_unsupported_type(): void
    {
        Http::fake();

        $cvText = 'Khalid Al-Mutairi - Solutions Architect with 8 years leading Laravel, microservices, and PostgreSQL teams.';
        $validPdfBytes = $this->buildMinimalPdf($cvText);

        // 1. Extensionless fake upload with application/pdf MIME type
        $extensionlessFake = UploadedFile::fake()
            ->createWithContent('resume', $validPdfBytes)
            ->mimeType('application/pdf');

        $extractor = new CvTextExtractor(
            $this->fakePdftotext(null),
            $this->fakeGemini(null),
        );

        $result = $extractor->extract($this->makeUploadRequest($extensionlessFake));

        $this->assertSame('resume', $result['filename']);
        $this->assertSame('upload', $result['input_method']);
        $this->assertStringContainsString('Khalid Al-Mutairi', $result['text']);
        $this->assertGreaterThanOrEqual(80, mb_strlen($result['text']));

        // 2. Real extensionless UploadedFile with no client MIME (relies on finfo sniffing via guessExtension)
        $tmpPath = tempnam(sys_get_temp_dir(), 'sirati_extless_');
        $this->assertNotFalse($tmpPath);
        try {
            file_put_contents($tmpPath, $validPdfBytes);
            $realExtensionless = new UploadedFile($tmpPath, 'resume', null, null, true);
            $realResult = $extractor->extract($this->makeUploadRequest($realExtensionless));
            $this->assertStringContainsString('Khalid Al-Mutairi', $realResult['text']);
        } finally {
            @unlink($tmpPath);
        }

        // Non-PDF/non-TXT file still rejects with serverCvFileTypeUnsupported
        $plainCsv = UploadedFile::fake()->createWithContent('resume.csv', "name,role\nAli,Engineer");
        try {
            $extractor->extract($this->makeUploadRequest($plainCsv));
            $this->fail('Expected ValidationException for unsupported file extension.');
        } catch (ValidationException $e) {
            $this->assertSame([ServerText::t('serverCvFileTypeUnsupported')], $e->errors()['resume_file']);
        }

        Http::assertNothingSent();
    }

    public function test_arabic_presentation_forms_b_and_bidi_controls_are_normalized_once_at_boundary(): void
    {
        Http::fake();

        // Generate arbitrary Presentation Forms-B sequences + Lam-Alef forms + explicit bidi controls across samples.
        $formsBPool = [
            "\u{FE8D}", "\u{FE8E}", // Alef
            "\u{FE91}", "\u{FE92}", // Beh
            "\u{FE97}", "\u{FE98}", // Teh
            "\u{FEA3}", "\u{FEA4}", // Hah
            "\u{FEA9}", "\u{FEAA}", // Dal
            "\u{FEAD}", "\u{FEAE}", // Reh
            "\u{FEB3}", "\u{FEB4}", // Seen
            "\u{FEDF}", "\u{FEE0}", // Lam
            "\u{FEE3}", "\u{FEE4}", // Meem
            "\u{FEE7}", "\u{FEE8}", // Noon
            "\u{FEF3}", "\u{FEF4}", // Yeh
            "\u{FEF7}", "\u{FEFB}", // Lam-Alef ligatures
        ];
        $bidiMarks = ["\u{200E}", "\u{200F}", "\u{202A}", "\u{202C}", "\u{2066}", "\u{2069}"];

        $random = new Randomizer(new Mt19937(808));

        for ($sample = 0; $sample < 10; $sample++) {
            $shaped = '';
            $wordCount = $random->getInt(8, 12);
            for ($w = 0; $w < $wordCount; $w++) {
                $len = $random->getInt(4, 6);
                $shaped .= $bidiMarks[$random->getInt(0, count($bidiMarks) - 1)];
                for ($c = 0; $c < $len; $c++) {
                    $shaped .= $formsBPool[$random->getInt(0, count($formsBPool) - 1)];
                }
                $shaped .= ' ';
            }
            $raw = trim($shaped).' — Senior Software Engineer Laravel & PostgreSQL 2025 Riyadh Saudi Arabia';
            $expected = trim(ArabicPdfText::normalizeExtracted($raw));

            $extractor = new CvTextExtractor(
                $this->fakePdftotext($raw),
                $this->fakeGemini(null),
            );

            $file = UploadedFile::fake()->createWithContent("arabic-{$sample}.pdf", "%PDF-1.4\n%stub");
            $result = $extractor->extract($this->makeUploadRequest($file));

            $this->assertSame($expected, $result['text']);
            $this->assertDoesNotMatchRegularExpression('/[\x{FE70}-\x{FEFF}]/u', $result['text']);
            $this->assertDoesNotMatchRegularExpression('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $result['text']);
            // Idempotent under a second normalization pass.
            $this->assertSame($result['text'], ArabicPdfText::normalizeExtracted($result['text']));
        }

        Http::assertNothingSent();
    }

    public function test_cesu8_and_invalid_utf8_bytes_do_not_wipe_extracted_cv_text(): void
    {
        Http::fake();

        $rawWithSurrogates = "Khaled Al-Mansoor \xED\xA0\xBD\xED\xB3\x8C Senior DevOps & Cloud Architect in Riyadh with 8 years managing Kubernetes, Terraform, and CI/CD pipelines.";
        $extractor = new CvTextExtractor(
            $this->fakePdftotext($rawWithSurrogates),
            $this->fakeGemini(null),
        );

        $file = UploadedFile::fake()->createWithContent('emoji-cesu8.pdf', "%PDF-1.4\n%stub");
        $result = $extractor->extract($this->makeUploadRequest($file));

        $this->assertStringContainsString('Khaled Al-Mansoor', $result['text']);
        $this->assertStringContainsString('Kubernetes', $result['text']);
        $this->assertGreaterThanOrEqual(80, mb_strlen($result['text']));
        $this->assertTrue(mb_check_encoding($result['text'], 'UTF-8'));
        Http::assertNothingSent();
    }

    public function test_dotted_non_pdf_filenames_and_mismatched_extensions_route_by_content_mime(): void
    {
        Http::fake();

        $pdfBody = 'Reem Al-Qahtani — Principal Product Designer with 7 years leading mobile design systems in Riyadh.';
        $pdfBytes = $this->buildMinimalPdf($pdfBody);
        $plainBody = 'Tariq Al-Zahrani — Senior Laravel Developer with 6 years building REST APIs and MySQL architectures in Jeddah.';

        $extractor = new CvTextExtractor(
            $this->fakePdftotext(null),
            $this->fakeGemini(null),
        );

        $tmpPdf = tempnam(sys_get_temp_dir(), 'sirati_mime_pdf_');
        $tmpTxt = tempnam(sys_get_temp_dir(), 'sirati_mime_txt_');
        $this->assertNotFalse($tmpPdf);
        $this->assertNotFalse($tmpTxt);

        try {
            file_put_contents($tmpPdf, $pdfBytes);
            file_put_contents($tmpTxt, $plainBody);

            // Real UploadedFile uses finfo on actual content rather than client filename extension.
            $dottedPdf = new UploadedFile($tmpPdf, 'Reem.CV.2025', null, null, true);
            $dottedResult = $extractor->extract($this->makeUploadRequest($dottedPdf));
            $this->assertStringContainsString('Principal Product Designer', $dottedResult['text']);

            $misnamedTxt = new UploadedFile($tmpPdf, 'resume.txt', null, null, true);
            $misnamedResult = $extractor->extract($this->makeUploadRequest($misnamedTxt));
            $this->assertStringNotContainsString('%PDF-1.4', $misnamedResult['text']);
            $this->assertStringContainsString('Principal Product Designer', $misnamedResult['text']);

            $misnamedPdf = new UploadedFile($tmpTxt, 'cv.pdf', null, null, true);
            $plainResult = $extractor->extract($this->makeUploadRequest($misnamedPdf));
            $this->assertSame($plainBody, $plainResult['text']);
        } finally {
            @unlink($tmpPdf);
            @unlink($tmpTxt);
        }

        Http::assertNothingSent();
    }

    public function test_whitespace_padded_short_text_escalates_to_tier3_gemini_and_filters_thinking_parts(): void
    {
        AiCallContext::clear();
        Cache::forget('gemini_pdf:daily:'.now()->toDateString());
        config(['services.pdf.gemini_daily_limit' => 2]);

        $paddedWatermark = 'CV'.str_repeat(' ', 95).'Page 1';
        $fullText = 'Faisal Al-Harbi — Cybersecurity Lead with 9 years in SOC operations, ISO 27001 audits, and cloud hardening in Riyadh.';

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'finishReason' => 'STOP',
                    'content' => [
                        'parts' => [
                            ['text' => 'INTERNAL REASONING THAT MUST BE STRIPPED', 'thought' => true],
                            ['text' => $fullText],
                        ],
                    ],
                ]],
                'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 30],
            ], 200),
        ]);

        $extractor = new CvTextExtractor(
            $this->fakePdftotext($paddedWatermark),
            app(GeminiPdfExtractor::class),
        );

        $file = UploadedFile::fake()->createWithContent('scanned-with-header.pdf', "%PDF-1.4\n%stub");
        $result = $extractor->extract($this->makeUploadRequest($file));

        $this->assertSame($fullText, $result['text']);
        $this->assertStringNotContainsString('INTERNAL REASONING', $result['text']);
        $this->assertSame([null, null], AiCallContext::pull());

        Http::assertSent(fn ($request) => data_get($request->data(), 'generationConfig.thinkingConfig.thinkingBudget') === 0
            && data_get($request->data(), 'generationConfig.maxOutputTokens') === 8192);

        // Daily limit enforcement: 2nd call allowed, 3rd skipped cleanly without HTTP.
        $gemini = app(GeminiPdfExtractor::class);
        $this->assertSame($fullText, $gemini->extract($file->getRealPath()));
        $this->assertNull($gemini->extract($file->getRealPath()));
        Http::assertSentCount(2);
    }

    private function makeUploadRequest(UploadedFile $file): Request
    {
        return Request::create('/analyze', 'POST', [], [], [
            'resume_file' => $file,
        ]);
    }

    private function fakePdftotext(?string $output): PdftotextExtractor
    {
        return new class($output) extends PdftotextExtractor
        {
            public function __construct(private readonly ?string $output) {}

            public function extract(string $path): ?string
            {
                return $this->output;
            }
        };
    }

    private function fakeGemini(?string $output): GeminiPdfExtractor
    {
        return new class($output) extends GeminiPdfExtractor
        {
            public function __construct(private readonly ?string $output) {}

            public function extract(string $path): ?string
            {
                return $this->output;
            }
        };
    }

    /**
     * Build a minimal, valid, uncompressed PDF 1.4 containing the given ASCII text.
     */
    private function buildMinimalPdf(string $asciiText): string
    {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $asciiText);
        $stream = "BT\n/F1 12 Tf\n72 720 Td\n({$escaped}) Tj\nET\n";
        $streamLen = strlen($stream);

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            4 => "<< /Length {$streamLen} >>\nstream\n{$stream}endstream",
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}
