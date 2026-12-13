<?php

namespace Tests\Unit;

use App\Cv\CvDocument;
use App\Cv\LanguageSkill;
use App\Cv\LocalizedText;
use App\Cv\PersonalDetails;
use App\Cv\ProficiencyStorageKeys;
use App\Cv\ResolvedCvDocument;
use App\Http\Requests\Cv\StoreGeneratedCvRequest;
use App\Services\Cv\TypstCvPdfRenderer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

class PdfLinksAndProficiencyTest extends TestCase
{
    /** @var list<string> */
    private array $tempPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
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

    public function test_http_url_normalization_and_scheme_allowlist_invariants(): void
    {
        $validCases = [
            'https://linkedin.com/in/sara-dev' => 'https://linkedin.com/in/sara-dev',
            'HTTPS://WWW.LINKEDIN.COM/in/sara-dev?trk=1' => 'https://WWW.LINKEDIN.COM/in/sara-dev?trk=1',
            'http://portfolio.example.org:8080/cv#top' => 'http://portfolio.example.org:8080/cv#top',
            'linkedin.com/in/khaled-alsaud' => 'https://linkedin.com/in/khaled-alsaud',
            'www.linkedin.com/in/khaled-alsaud' => 'https://www.linkedin.com/in/khaled-alsaud',
            'www.siratie.com/projects/alpha' => 'https://www.siratie.com/projects/alpha',
            'github.com/sirati/typst-engine' => 'https://github.com/sirati/typst-engine',
            'example.dev/demo/v2' => 'https://example.dev/demo/v2',
        ];

        foreach ($validCases as $input => $expected) {
            $actual = TypstCvPdfRenderer::normalizeHttpUrl($input);
            $this->assertSame($expected, $actual, "Failed normalizing valid URL: {$input}");
            $this->assertMatchesRegularExpression('/^https?:\/\//', (string) $actual);
        }

        $rejectedInputs = [
            '',
            '   ',
            'javascript:alert(1)',
            'JAVASCRIPT:alert(document.cookie)',
            'data:text/html,<script>alert(1)</script>',
            'vbscript:msgbox(1)',
            'file:///etc/passwd',
            'ftp://files.example.com/cv.pdf',
            'mailto:user@example.com',
            'tel:+966501234567',
            '//evil.example.com/phish',
            'https://example.com/bad path',
            'https://example.com/"onclick="alert(1)',
            'http:missing-slashes.com',
            'Node.js',
            'Vue.js',
            'ASP.NET',
            'v2.0',
            'Backend API',
        ];

        foreach ($rejectedInputs as $input) {
            $this->assertNull(
                TypstCvPdfRenderer::normalizeHttpUrl($input),
                "Unsafe or non-URL input must be rejected: {$input}",
            );
        }
    }

    public function test_ksa_and_international_phone_normalization_invariants(): void
    {
        $validPhones = [
            '0501234567' => 'tel:+966501234567',
            '055 987 6543' => 'tel:+966559876543',
            '059-111-2222' => 'tel:+966591112222',
            '٠٥٠١٢٣٤٥٦٧' => 'tel:+966501234567',
            '00966501234567' => 'tel:+966501234567',
            '966501234567' => 'tel:+966501234567',
            '+966 50 123 4567' => 'tel:+966501234567',
            '+966 (55) 432-1098' => 'tel:+966554321098',
            '+44 20 7946 0958' => 'tel:+442079460958',
            '001 415 555 0199' => 'tel:+14155550199',
        ];

        foreach ($validPhones as $input => $expected) {
            $this->assertSame($expected, TypstCvPdfRenderer::normalizeTelUri($input), "Phone failed: {$input}");
        }

        foreach (['', 'Riyadh, KSA', '12345', '050-ABC-1234', 'javascript:12345678'] as $invalid) {
            $this->assertNull(TypstCvPdfRenderer::normalizeTelUri($invalid), "Invalid phone must be null: {$invalid}");
        }
    }

    public function test_typst_renders_clickable_ats_safe_links_for_contacts_and_projects_and_blocks_unsafe_schemes(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $doc = CvDocument::fromArray([
            'schema_version' => 1,
            'export_language' => 'ar',
            'personal' => [
                'full_name' => ['ar' => 'سارة القحطاني', 'en' => 'Sara Al-Qahtani'],
                'headline' => ['ar' => 'مهندسة برمجيات', 'en' => 'Software Engineer'],
                'email' => 'sara.dev@siratie.com',
                'phone' => '050 123 4567',
                'linkedin' => 'linkedin.com/in/sara-qahtani',
                'location' => ['ar' => 'الرياض', 'en' => 'Riyadh'],
            ],
            'projects' => [
                [
                    'name' => ['ar' => 'منصة سيرتي', 'en' => 'Sirati Platform'],
                    'url' => 'www.siratie.com/demo',
                    'description' => ['ar' => 'وصف المشروع', 'en' => 'Project summary'],
                ],
                [
                    'name' => ['ar' => 'مشروع غير آمن', 'en' => 'Unsafe Project'],
                    'url' => 'javascript:alert(1)',
                    'description' => ['ar' => 'اختبار أمان', 'en' => 'Security test'],
                ],
            ],
        ]);

        foreach (['ar', 'en'] as $lang) {
            $source = $renderer->renderTypstSource($doc->resolve($lang), 'ats-classic-professional', $lang);

            // Clickable tel: link with normalized +966 href and preserved human-readable display text
            $this->assertStringContainsString('#link("tel:+966501234567")[#text(dir: ltr)[050 123 4567]]', $source);
            // Clickable mailto: link with escaped @ in visible text
            $this->assertStringContainsString('#link("mailto:sara.dev@siratie.com")[#text(dir: ltr)[sara.dev\\@siratie.com]]', $source);
            // Bare linkedin.com normalized to https:// in href while keeping visible display text
            $this->assertStringContainsString('#link("https://linkedin.com/in/sara-qahtani")[#text(dir: ltr)[linkedin.com/in/sara-qahtani]]', $source);
            // Bare project URL normalized to https://
            $this->assertStringContainsString('#link("https://www.siratie.com/demo")[#text(dir: ltr)[www.siratie.com/demo]]', $source);
            // Unsafe scheme NEVER emitted as a #link(...)
            $this->assertStringNotContainsString('#link("javascript:', $source);
        }
    }

    public function test_blade_template_renders_clickable_ats_safe_contact_links_and_blocks_unsafe_schemes(): void
    {
        $html = view('generated-cvs.templates.ats-classic-professional', [
            'cv' => [
                'style' => config('cv_templates.style_defaults'),
                'direction' => 'rtl',
                'language' => 'ar',
                'watermark' => false,
                'candidate' => [
                    'name' => 'أحمد الحربي',
                    'target_job_title' => 'مهندس نظم',
                    'photo' => null,
                    'contacts' => [
                        '055 222 3333',
                        'ahmed@siratie.com',
                        'linkedin.com/in/ahmed-harbi',
                        'javascript:alert(1)',
                        'الرياض، السعودية',
                    ],
                ],
                'structured_sections' => [],
                'contentHtml' => '',
            ],
        ])->render();

        $this->assertStringContainsString('<a href="tel:+966552223333">055 222 3333</a>', $html);
        $this->assertStringContainsString('<a href="mailto:ahmed@siratie.com">ahmed@siratie.com</a>', $html);
        $this->assertStringContainsString('<a href="https://linkedin.com/in/ahmed-harbi">linkedin.com/in/ahmed-harbi</a>', $html);
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringContainsString('<span class="contact-item">الرياض، السعودية</span>', $html);
    }

    public function test_store_generated_cv_request_normalizes_bare_urls_and_enforces_http_https_allowlist(): void
    {
        $basePayload = [
            'full_name' => 'Sara Al-Qahtani',
            'email' => 'sara@siratie.com',
            'phone' => '0501234567',
            'target_job_title' => 'Backend Engineer',
            'language' => 'en',
            'skills_input' => 'PHP, Laravel, PostgreSQL',
            'is_fresh_graduate' => true,
            'education_input' => 'BSc Computer Science, King Saud University, 2022',
        ];

        $validNormalized = [
            'linkedin.com/in/sara' => 'https://linkedin.com/in/sara',
            'www.linkedin.com/in/sara' => 'https://www.linkedin.com/in/sara',
            'https://linkedin.com/in/sara' => 'https://linkedin.com/in/sara',
            'http://linkedin.com/in/sara' => 'http://linkedin.com/in/sara',
            '' => null,
            '   ' => null,
        ];

        foreach ($validNormalized as $rawLinkedin => $expected) {
            $request = $this->makePreparedRequest([...$basePayload, 'linkedin' => $rawLinkedin]);
            $validator = Validator::make($request->all(), $request->rules());

            $this->assertFalse(
                $validator->fails(),
                'Expected valid linkedin input to pass: '.var_export($rawLinkedin, true).' errors='.json_encode($validator->errors()->toArray()),
            );
            $this->assertSame($expected, $request->input('linkedin'));
        }

        $rejectedSchemes = [
            'javascript:alert(1)',
            'JaVaScRiPt:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'vbscript:msgbox(1)',
            'file:///etc/passwd',
            'ftp://example.com/profile',
            'not-a-valid-url',
        ];

        foreach ($rejectedSchemes as $badLinkedin) {
            $request = $this->makePreparedRequest([...$basePayload, 'linkedin' => $badLinkedin]);
            $validator = Validator::make($request->all(), $request->rules());

            $this->assertTrue(
                $validator->fails(),
                "Expected unsafe/invalid linkedin to fail validation: {$badLinkedin}",
            );
            $this->assertArrayHasKey('linkedin', $validator->errors()->toArray());
        }
    }

    public function test_arabic_proficiency_aliases_map_to_english_and_never_leak_arabic_into_english_pdf(): void
    {
        $cleanAliases = [
            'اللغة الأم' => 'Native',
            'طليق' => 'Fluent',
            'متقدم' => 'Advanced',
            'متوسط' => 'Intermediate',
            'أساسي' => 'Elementary',
        ];

        foreach ($cleanAliases as $ar => $expectedEn) {
            $this->assertSame($expectedEn, ProficiencyStorageKeys::LANGUAGE_LEVEL[$ar] ?? null);

            // Round-trip via fillEmptyEnglish including whitespace-padded Arabic inputs
            $hydrated = ProficiencyStorageKeys::fillEmptyEnglish(
                LocalizedText::make(ar: '  '.$ar.'  ', en: ''),
                ProficiencyStorageKeys::LANGUAGE_LEVEL,
            );
            $this->assertSame($expectedEn, $hydrated->en);
            $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $hydrated->en);
        }

        // Full English Typst document with all clean Arabic aliases and empty English levels must have ZERO Arabic leakage.
        $languages = [];
        $idx = 0;
        foreach (ProficiencyStorageKeys::LANGUAGE_LEVEL as $ar => $en) {
            $languages[] = LanguageSkill::fromArray([
                'name' => ['ar' => 'لغة '.$idx, 'en' => 'Lang'.$idx],
                'level' => ['ar' => $ar, 'en' => ''],
            ]);
            $idx++;
        }

        $document = new CvDocument(
            exportLanguage: 'en',
            personal: new PersonalDetails(
                fullName: LocalizedText::make(ar: 'خالد العتيبي', en: 'Khaled Al-Otaibi'),
                headline: LocalizedText::make(ar: 'مهندس برمجيات', en: 'Software Engineer'),
                email: 'khaled@siratie.com',
                phone: '0551234567',
                linkedin: 'linkedin.com/in/khaled',
                location: LocalizedText::make(ar: 'الرياض', en: 'Riyadh'),
            ),
            languages: $languages,
        );

        $renderer = new TypstCvPdfRenderer;
        $enTypst = $renderer->renderTypstSource($document->resolve('en'), 'ats-classic-professional', 'en');

        $this->assertDoesNotMatchRegularExpression(
            '/\p{Arabic}/u',
            $enTypst,
            'English Typst output must never leak Arabic proficiency strings.',
        );
        foreach ($cleanAliases as $expectedEn) {
            $this->assertStringContainsString($expectedEn, $enTypst);
        }
    }

    public function test_typst_pagination_uses_sticky_headings_and_splits_experience_entry_header_from_body(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $doc = CvDocument::fromArray([
            'schema_version' => 1,
            'export_language' => 'en',
            'personal' => [
                'full_name' => ['en' => 'Noura Al-Harbi'],
                'headline' => ['en' => 'Staff Engineer'],
            ],
            'experience' => [
                [
                    'title' => ['en' => 'Principal Systems Architect'],
                    'company' => ['en' => 'Riyadh Cloud Systems'],
                    'location' => ['en' => 'Riyadh'],
                    'start_date' => '2020-01',
                    'is_current' => true,
                    'narrative' => ['en' => "First long narrative paragraph.\nSecond long narrative paragraph."],
                    'bullets' => [
                        ['en' => 'Bullet one describing high-impact architecture work.'],
                        ['en' => 'Bullet two describing distributed caching improvements.'],
                    ],
                ],
            ],
        ])->resolve('en');

        foreach (array_keys(TypstCvPdfRenderer::TEMPLATE_PROFILES) as $slug) {
            $source = $renderer->renderTypstSource($doc, $slug, 'en');

            // Every section heading block across all 6 templates must be sticky.
            $this->assertMatchesRegularExpression('/^#block\([^\n]*sticky:\s*true[^\n]*\)\[[^\n]*(?:EXPERIENCE|Experience)\]/m', $source, "Missing sticky heading in {$slug}");

            // Experience entry header must be in a non-breakable sticky block,
            // while description and bullets must appear OUTSIDE that block.
            $headerPos = strpos($source, '#block(width: 100%, breakable: false, sticky: true)[');
            $this->assertNotFalse($headerPos, "Expected non-breakable sticky entry header in {$slug}");

            $headerClosePos = strpos($source, "\n]", $headerPos);
            $this->assertNotFalse($headerClosePos);

            $headerChunk = substr($source, $headerPos, $headerClosePos - $headerPos);
            $this->assertStringContainsString('Principal Systems Architect', $headerChunk);
            $this->assertStringContainsString('Riyadh Cloud Systems', $headerChunk);
            $this->assertStringNotContainsString('First long narrative paragraph.', $headerChunk);
            $this->assertStringNotContainsString('Bullet one describing', $headerChunk);

            $afterHeader = substr($source, $headerClosePos);
            $this->assertStringContainsString('First long narrative paragraph.', $afterHeader);
            $this->assertStringContainsString('- Bullet one describing high-impact architecture work.', $afterHeader);
            $this->assertStringContainsString('- Bullet two describing distributed caching improvements.', $afterHeader);
        }
    }

    public function test_arabic_rtl_bidi_isolates_latin_tech_tokens_and_cefr_codes(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $tokens = [
            'C++' => '#text(dir: ltr)[C++]',
            'g++' => '#text(dir: ltr)[g++]',
            'C#' => '#text(dir: ltr)[C\\#]',
            'F#' => '#text(dir: ltr)[F\\#]',
            '.NET' => '#text(dir: ltr)[.NET]',
            '.NET_Core' => '#text(dir: ltr)[.NET\\_Core]',
            '(A1)' => '#text(dir: ltr)[(A1)]',
            '(A2)' => '#text(dir: ltr)[(A2)]',
            '(B1)' => '#text(dir: ltr)[(B1)]',
            '(B2)' => '#text(dir: ltr)[(B2)]',
            '(C1)' => '#text(dir: ltr)[(C1)]',
            '(C2)' => '#text(dir: ltr)[(C2)]',
            '(C2 / Fluent)' => '#text(dir: ltr)[(C2 / Fluent)]',
        ];

        foreach ($tokens as $token => $expectedFragment) {
            $arabicSentence = "خبرة عملية متقدمة في {$token} داخل بيئات الإنتاج.";
            $formattedAr = $renderer->formatText($arabicSentence, 'ar');

            $this->assertStringContainsString($expectedFragment, $formattedAr, "Failed RTL isolation for token: {$token}");
            $this->assertStringContainsString('خبرة عملية متقدمة في', $formattedAr);

            $formattedEn = $renderer->formatText("Experience with {$token} in production.", 'en');
            $this->assertStringNotContainsString('#text(dir: ltr)', $formattedEn, "EN must not add redundant dir:ltr for {$token}");
        }
    }

    public function test_typst_avatar_stages_fixed_name_image_in_sandbox_and_rejects_non_images(): void
    {
        $renderer = new TypstCvPdfRenderer;
        $doc = CvDocument::fromArray([
            'schema_version' => 1,
            'export_language' => 'en',
            'personal' => [
                'full_name' => ['en' => 'Maha Al-Dossary'],
                'headline' => ['en' => 'Product Designer'],
                'email' => 'maha@siratie.com',
            ],
        ])->resolve('en');

        // 1x1 valid PNG bytes
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        $pngPath = $this->tempPath('custom-user-photo-name.png');
        file_put_contents($pngPath, (string) $pngBytes);

        // Source renders fixed-name avatar.png across all 6 templates and never leaks host path.
        foreach (array_keys(TypstCvPdfRenderer::TEMPLATE_PROFILES) as $slug) {
            $source = $renderer->renderTypstSource($doc, $slug, 'en', avatarPath: $pngPath);
            $this->assertStringContainsString('#image("avatar.png"', $source, "Missing avatar image in {$slug}");
            $this->assertStringNotContainsString('custom-user-photo-name.png', $source, "Host filename must never leak into Typst source in {$slug}");
        }

        // Compile via shim verifies ONLY avatar.png is staged into --root and cleaned up afterward.
        $stateFile = $this->tempPath('avatar-shim-state.json');
        $shim = $this->createTypstShim($stateFile);

        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $shim,
            'services.typst.timeout' => 5,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $pdf = $renderer->renderPdf($doc, 'ats-classic-professional', 'en', avatarPath: $pngPath);
        $this->assertStringStartsWith('%PDF-1.7', $pdf);

        /** @var array{root_dir: string, root_entries: list<string>, stdin: string} $recorded */
        $recorded = json_decode((string) file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['avatar.png'], $recorded['root_entries']);
        $this->assertStringContainsString('#image("avatar.png"', $recorded['stdin']);
        $this->assertDirectoryDoesNotExist($recorded['root_dir']);

        // Fake image (plain text with .png extension) must be rejected — sandbox stays empty and no #image emitted.
        $fakePngPath = $this->tempPath('not-really-an-image.png');
        file_put_contents($fakePngPath, 'not a png file at all');

        $fakeStateFile = $this->tempPath('fake-avatar-shim-state.json');
        config(['services.typst.binary' => $this->createTypstShim($fakeStateFile)]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $renderer->renderPdf($doc, 'ats-classic-professional', 'en', avatarPath: $fakePngPath);

        /** @var array{root_dir: string, root_entries: list<string>, stdin: string} $fakeRecorded */
        $fakeRecorded = json_decode((string) file_get_contents($fakeStateFile), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $fakeRecorded['root_entries']);
        $this->assertStringNotContainsString('#image(', $fakeRecorded['stdin']);
        $this->assertDirectoryDoesNotExist($fakeRecorded['root_dir']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makePreparedRequest(array $payload): StoreGeneratedCvRequest
    {
        $request = StoreGeneratedCvRequest::create('/api/generated-cvs', 'POST', $payload);
        $method = new \ReflectionMethod($request, 'prepareForValidation');
        $method->invoke($request);

        return $request;
    }

    private function createTypstShim(string $stateFile): string
    {
        $dir = $this->tempPath('typst-avatar-shim-'.Str::uuid()->toString());
        mkdir($dir, 0755, true);

        $workerScript = $dir.DIRECTORY_SEPARATOR.'worker.php';
        $phpCode = <<<'PHP'
<?php
$argvList = $_SERVER['argv'] ?? [];
$rootIdx = array_search('--root', $argvList, true);
$rootDir = ($rootIdx !== false && isset($argvList[$rootIdx + 1])) ? $argvList[$rootIdx + 1] : '';
$entries = [];
if ($rootDir !== '' && is_dir($rootDir)) {
    foreach (scandir($rootDir) ?: [] as $e) {
        if ($e !== '.' && $e !== '..') {
            $entries[] = $e;
        }
    }
}
$stdin = (string) stream_get_contents(STDIN);
file_put_contents(%STATE_FILE%, json_encode([
    'root_dir' => $rootDir,
    'root_entries' => $entries,
    'stdin' => $stdin,
]));
fwrite(STDOUT, "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
exit(0);
PHP;
        file_put_contents($workerScript, str_replace('%STATE_FILE%', var_export($stateFile, true), $phpCode));

        if ('\\' === DIRECTORY_SEPARATOR) {
            $shimPath = $dir.DIRECTORY_SEPARATOR.'typst-shim.cmd';
            file_put_contents($shimPath, '@echo off'."\r\n".'"'.PHP_BINARY.'" -d display_startup_errors=0 -d display_errors=0 "'.$workerScript.'" %*'."\r\n");

            return $shimPath;
        }

        $shimPath = $dir.DIRECTORY_SEPARATOR.'typst-shim';
        file_put_contents($shimPath, "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -d display_startup_errors=0 -d display_errors=0 '.escapeshellarg($workerScript).' "$@"'."\n");
        chmod($shimPath, 0755);

        return $shimPath;
    }

    private function tempPath(string $name): string
    {
        $path = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sirati-links-test-'.$name;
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
