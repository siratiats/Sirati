<?php

namespace Tests\Feature;

use App\Cv\CvDocument;
use App\Cv\ExperienceEntry;
use App\Cv\LocalizedText;
use App\Cv\PersonalDetails;
use App\Cv\ResolvedCvDocument;
use App\Models\CvTemplate;
use App\Models\GeneratedCv;
use App\Services\Cv\CvMarkdownRenderer;
use App\Services\Cv\TypstCvPdfRenderer;
use App\Services\CvTemplateRenderer;
use Illuminate\Support\Str;
use ReflectionMethod;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class P0PdfTypstTemplateTest extends TestCase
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

    public function test_b32_arabic_date_ranges_stay_rtl_while_latin_and_numeric_dates_stay_ltr(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $arabicRanges = [
            ['start_date' => '2020-01', 'is_current' => true],
            ['start_date' => '2018-06', 'end_date' => '2022-11', 'is_current' => false],
            ['start_date' => '2019-09', 'end_date' => '2023-03', 'is_current' => false],
        ];

        $experienceEntries = [];
        foreach ($arabicRanges as $idx => $range) {
            $experienceEntries[] = new ExperienceEntry(
                title: LocalizedText::forLanguage('ar', 'مهندس برمجيات '.($idx + 1)),
                company: LocalizedText::forLanguage('ar', 'شركة التقنية'),
                startDate: $range['start_date'],
                endDate: $range['end_date'] ?? null,
                isCurrent: $range['is_current'],
            );
        }

        $docAr = (new CvDocument(experience: $experienceEntries))->resolve('ar');

        foreach (array_keys(TypstCvPdfRenderer::TEMPLATE_PROFILES) as $slug) {
            $source = $renderer->renderTypstSource($docAr, $slug, 'ar');

            $this->assertDoesNotMatchRegularExpression(
                '/#text\(dir:\s*ltr\)\[[^\]]*\p{Arabic}[^\]]*\]/u',
                $source,
                "Arabic date range must not be wrapped in #text(dir: ltr) for template {$slug}.",
            );
            $this->assertStringContainsString('يناير 2020', $source);
            $this->assertStringContainsString('حتى الآن', $source);
        }

        // Also test explicit arrangedSections with arbitrary Arabic & purely numeric/Latin date ranges
        // across both experience and education sections.
        $mixedSections = [
            [
                'id' => 'experience',
                'key' => 'experience',
                'type' => 'entries',
                'title' => 'الخبرة المهنية',
                'entries' => [
                    ['title' => 'مهندس أول', 'subtitle' => 'أ', 'date_range' => 'يناير 2020 - الآن'],
                    ['title' => 'مطور', 'subtitle' => 'ب', 'date_range' => '2020 – 2024'],
                    ['title' => 'متدرب', 'subtitle' => 'ج', 'date_range' => 'Jan 2019 – Dec 2019'],
                ],
            ],
            [
                'id' => 'education',
                'key' => 'education',
                'type' => 'entries',
                'title' => 'التعليم',
                'entries' => [
                    ['title' => 'ماجستير', 'subtitle' => 'جامعة', 'date_range' => 'سبتمبر 2017 – يونيو 2019'],
                    ['title' => 'بكالوريوس', 'subtitle' => 'جامعة', 'date_range' => '2013 - 2017'],
                ],
            ],
        ];

        $arMixedSource = $renderer->renderTypstSource($docAr, 'ats-classic-professional', 'ar', false, $mixedSections);
        $this->assertStringNotContainsString('#text(dir: ltr)[يناير 2020 - الآن]', $arMixedSource);
        $this->assertStringNotContainsString('#text(dir: ltr)[سبتمبر 2017 – يونيو 2019]', $arMixedSource);
        $this->assertStringContainsString('#text(dir: ltr)[2020 – 2024]', $arMixedSource);
        $this->assertStringContainsString('#text(dir: ltr)[Jan 2019 – Dec 2019]', $arMixedSource);
        $this->assertStringContainsString('#text(dir: ltr)[2013 - 2017]', $arMixedSource);

        // English documents must not emit redundant #text(dir: ltr) around dates.
        $enMixedSource = $renderer->renderTypstSource($docAr, 'ats-classic-professional', 'en', false, $mixedSections);
        $this->assertStringNotContainsString('#text(dir: ltr)', $enMixedSource);
    }

    public function test_b32_name_color_is_applied_independently_and_rejects_invalid_values(): void
    {
        $renderer = new TypstCvPdfRenderer;
        $doc = (new CvDocument(
            personal: new PersonalDetails(fullName: LocalizedText::forLanguage('en', 'Candidate Name')),
            summary: LocalizedText::forLanguage('en', 'Experienced backend engineer.'),
        ))->resolve('en');

        $colorPairs = [
            ['#ff0000', '#0000ff'],
            ['#1a2b3c', '#9d8e7f'],
            ['#006633', '#cc5500'],
        ];

        foreach ($colorPairs as [$nameColor, $headingColor]) {
            foreach (array_keys(TypstCvPdfRenderer::TEMPLATE_PROFILES) as $slug) {
                $template = new CvTemplate([
                    'slug' => $slug,
                    'name_ar' => 'ت',
                    'name_en' => 'T',
                    'color_tokens' => ['primary' => '#111111', 'accent' => '#222222'],
                    'config_json' => [
                        'style' => [
                            'name_color' => $nameColor,
                            'heading_color' => $headingColor,
                        ],
                    ],
                ]);

                $source = $renderer->renderTypstSource($doc, $template, 'en');

                $this->assertMatchesRegularExpression(
                    '/fill:\s*rgb\("'.preg_quote($nameColor, '/').'"\)[^\]]*\[CANDIDATE NAME|fill:\s*rgb\("'.preg_quote($nameColor, '/').'"\)\]\[Candidate Name/i',
                    $source,
                    "Template {$slug} must render candidate name using name_color {$nameColor}.",
                );
                $this->assertStringContainsString(
                    'rgb("'.$headingColor.'")',
                    $source,
                    "Template {$slug} must still apply heading_color {$headingColor}.",
                );
            }
        }

        // Without explicit name_color, primary color applies to name while heading_color applies to headings.
        $primaryOnlyTemplate = new CvTemplate([
            'slug' => 'ats-classic-professional',
            'name_ar' => 'ت',
            'name_en' => 'T',
            'color_tokens' => ['primary' => '#334455'],
            'config_json' => ['style' => ['heading_color' => '#aa2288']],
        ]);
        $primaryOnlySource = $renderer->renderTypstSource($doc, $primaryOnlyTemplate, 'en');
        $this->assertMatchesRegularExpression('/rgb\("#334455"\)[^\[]*\[CANDIDATE NAME\]/', $primaryOnlySource);
        $this->assertStringContainsString('rgb("#aa2288")', $primaryOnlySource);

        // Invalid / injection name_color must be rejected cleanly.
        $maliciousTemplate = new CvTemplate([
            'slug' => 'ats-classic-professional',
            'name_ar' => 'ت',
            'name_en' => 'T',
            'color_tokens' => ['primary' => '#123456'],
            'config_json' => ['style' => ['name_color' => 'red"); #include "/etc/passwd" //']],
        ]);
        $maliciousSource = $renderer->renderTypstSource($doc, $maliciousTemplate, 'en');
        $this->assertStringNotContainsString('#include', $maliciousSource);
        $this->assertMatchesRegularExpression('/rgb\("#123456"\)[^\[]*\[CANDIDATE NAME\]/', $maliciousSource);
    }

    public function test_b32_semicolons_after_ltr_blocks_are_escaped_so_typst_preserves_them(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $inputs = [
            'البريد: user@example.com; الهاتف: 0501234567',
            'الموقع: https://siratie.com/cv; البريد: hr@company.sa; الهاتف: +966501234567',
            'اللغة (B2/English); المهارة C#; الإطار .NET_Core; نهاية',
            'الرابط https://example.com/a; متابعة',
            'البريد: a@b.com;; متابعة',
        ];

        foreach ($inputs as $input) {
            $formatted = $renderer->formatText($input, 'ar');

            $this->assertStringNotContainsString(
                '];',
                $formatted,
                "Unescaped semicolon immediately after ']' would be eaten by Typst for: {$input}",
            );
            $this->assertStringContainsString(
                ']\\;',
                $formatted,
                "Expected escaped semicolon after LTR block for: {$input}",
            );
        }

        // Plain semicolons not immediately after a closing code-call bracket remain untouched.
        $plain = $renderer->formatText('خبرة في التصميم; خبرة في الإدارة', 'ar');
        $this->assertStringContainsString('التصميم; خبرة', $plain);
        $this->assertStringNotContainsString('\\;', $plain);

        // Full Typst source must preserve escaped semicolons when rendering Arabic text.
        $doc = (new CvDocument(
            summary: LocalizedText::forLanguage('ar', 'البريد: dev@siratie.com; الهاتف: 0551112233'),
        ))->resolve('ar');
        $source = $renderer->renderTypstSource($doc, 'ats-classic-professional', 'ar');
        $this->assertStringNotContainsString('];', $source);
        $this->assertStringContainsString(']\\;', $source);
    }

    public function test_b32_font_paths_resolve_to_absolute_realpath_and_filter_invalid_entries(): void
    {
        $relativeExisting = 'resources/fonts/liberation-sans';
        $relativeWithDotDot = 'resources/fonts/liberation-sans/../ibm-plex-sans-arabic';
        $existingFile = 'composer.json';
        $nonExistent = 'resources/fonts/does-not-exist-xyz';

        config([
            'services.typst.font_paths' => [
                '  '.$relativeExisting.'  ',
                $relativeWithDotDot,
                $nonExistent,
                $existingFile,
                '',
                '   ',
                null,
                123,
            ],
        ]);

        $renderer = new TypstCvPdfRenderer;
        $method = new ReflectionMethod($renderer, 'configuredFontPaths');
        $method->setAccessible(true);
        /** @var list<string> $paths */
        $paths = $method->invoke($renderer);

        $expected = [
            realpath(base_path($relativeExisting)),
            realpath(base_path($relativeWithDotDot)),
        ];
        $this->assertSame($expected, $paths);

        foreach ($paths as $path) {
            $this->assertMatchesRegularExpression('/^(?:[A-Za-z]:[\\\\\/]|\/)/', $path, "Font path must be absolute: {$path}");
            $this->assertStringNotContainsString('..', $path, "Font path must be canonicalized via realpath(): {$path}");
            $this->assertDirectoryExists($path);
        }

        // Verify the compiled command passed to Typst receives the resolved absolute font paths.
        $stateFile = $this->tempPath('typst-fonts-state.json');
        $shim = $this->createTypstShim($stateFile);
        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $shim,
            'services.typst.timeout' => 5,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $doc = (new CvDocument(
            personal: new PersonalDetails(fullName: LocalizedText::forLanguage('en', 'Font Path Test')),
            summary: LocalizedText::forLanguage('en', 'Summary'),
        ))->resolve('en');

        $pdf = $renderer->renderPdf($doc, 'ats-classic-professional', 'en');
        $this->assertStringStartsWith('%PDF-', $pdf);

        /** @var array{argv: list<string>} $recorded */
        $recorded = json_decode((string) file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR);
        $fontArgs = [];
        for ($i = 0; $i < count($recorded['argv']); $i++) {
            if ($recorded['argv'][$i] === '--font-path' && isset($recorded['argv'][$i + 1])) {
                $fontArgs[] = $recorded['argv'][$i + 1];
            }
        }
        $this->assertSame($expected, $fontArgs);
    }

    public function test_b33_hiding_all_sections_never_resurrects_them_in_typst_or_mpdf_artifacts(): void
    {
        $cv = new GeneratedCv([
            'full_name' => 'Visible Candidate Header',
            'email' => 'visible@example.com',
            'phone' => '+966500000001',
            'language' => 'ar',
            'summary_input' => 'ملخص مخفي لا يجب ظهوره',
            'skills_input' => 'HiddenSkillAlpha, HiddenSkillBeta',
            'generated_markdown' => "## الملخص المهني\nملخص مخفي لا يجب ظهوره\n\n## المهارات\nHiddenSkillAlpha, HiddenSkillBeta",
            'document' => [
                'personal' => [
                    'full_name' => ['ar' => 'مرشح ظاهر', 'en' => 'Visible Candidate Header'],
                    'email' => 'visible@example.com',
                    'phone' => '+966500000001',
                ],
                'summary' => ['ar' => 'ملخص مخفي لا يجب ظهوره', 'en' => 'Secret Hidden Summary Body'],
                'skills' => [
                    ['name' => ['ar' => 'HiddenSkillAlpha', 'en' => 'HiddenSkillAlpha']],
                    ['name' => ['ar' => 'HiddenSkillBeta', 'en' => 'HiddenSkillBeta']],
                ],
            ],
        ]);

        $allHiddenTemplate = new CvTemplate([
            'slug' => 'ats-classic-professional',
            'renderer_key' => 'classic_rtl',
            'name_ar' => 'كلاسيكي',
            'name_en' => 'Classic',
            'config_json' => ['hidden_sections' => ['summary', 'skills']],
        ]);

        // 1. Typst path: CvTemplateRenderer must pass [] (not null) to Typst renderer.
        $captured = (object) ['arrangedSections' => 'unset', 'typstSource' => ''];
        $spyTypst = new class($captured) extends TypstCvPdfRenderer
        {
            public function __construct(private object $captured) {}

            public static function isAvailable(): bool
            {
                return true;
            }

            public function renderPdf(
                ResolvedCvDocument $document,
                string|CvTemplate $template = 'ats-classic-professional',
                ?string $language = null,
                bool $watermark = false,
                ?array $arrangedSections = null,
                ?string $avatarPath = null,
            ): string {
                $this->captured->arrangedSections = $arrangedSections;
                $this->captured->typstSource = $this->renderTypstSource(
                    $document,
                    $template,
                    $language,
                    $watermark,
                    $arrangedSections,
                    $avatarPath,
                );

                return "%PDF-1.7\n%%EOF\n";
            }
        };

        $renderer = new CvTemplateRenderer(
            markdownRenderer: app(CvMarkdownRenderer::class),
            typstRenderer: $spyTypst,
        );

        config(['services.typst.enabled' => true]);
        $uncached = new ReflectionMethod($renderer, 'renderPdfBlobUncached');
        $uncached->setAccessible(true);
        $uncached->invoke($renderer, $cv, $allHiddenTemplate, 'en');

        $this->assertSame([], $captured->arrangedSections, 'CvTemplateRenderer must pass [] (not null) when all sections are hidden.');
        $this->assertStringContainsString('VISIBLE CANDIDATE HEADER', $captured->typstSource);
        $this->assertStringNotContainsString('Secret Hidden Summary Body', $captured->typstSource);
        $this->assertStringNotContainsString('HiddenSkillAlpha', $captured->typstSource);
        $this->assertStringNotContainsString('HiddenSkillBeta', $captured->typstSource);
        $this->assertStringNotContainsString('PROFESSIONAL SUMMARY', $captured->typstSource);
        $this->assertStringNotContainsString('SKILLS', $captured->typstSource);

        // 2. mPDF fallback path: viewModel contentHtml must be empty, Blade HTML and actual PDF text must omit hidden sections.
        config(['services.typst.enabled' => false]);
        $vm = $renderer->viewModel($cv, $allHiddenTemplate, false, 'en', true);
        $this->assertSame([], $vm['structured_sections']);
        $this->assertSame('', $vm['contentHtml']);

        $renderView = new ReflectionMethod($renderer, 'renderView');
        $renderView->setAccessible(true);
        $bladeHtml = (string) $renderView->invoke($renderer, $cv, $allHiddenTemplate, $vm);
        $this->assertStringContainsString('Visible Candidate Header', $bladeHtml);
        $this->assertStringNotContainsString('Secret Hidden Summary Body', $bladeHtml);
        $this->assertStringNotContainsString('ملخص مخفي لا يجب ظهوره', $bladeHtml);
        $this->assertStringNotContainsString('HiddenSkillAlpha', $bladeHtml);
        $this->assertStringNotContainsString('HiddenSkillBeta', $bladeHtml);

        $mpdfResult = $uncached->invoke($renderer, $cv, $allHiddenTemplate, 'en');
        $this->assertStringStartsWith('%PDF-', $mpdfResult['bytes']);
        $pdfText = (new Parser)->parseContent($mpdfResult['bytes'])->getText();
        $this->assertStringContainsStringIgnoringCase('Visible Candidate Header', $pdfText);
        $this->assertStringNotContainsString('Secret Hidden Summary Body', $pdfText);
        $this->assertStringNotContainsString('HiddenSkillAlpha', $pdfText);
        $this->assertStringNotContainsString('HiddenSkillBeta', $pdfText);

        // 3. Partial hiding still preserves visible sections.
        $partialTemplate = new CvTemplate([
            'slug' => 'ats-classic-professional',
            'renderer_key' => 'classic_rtl',
            'name_ar' => 'كلاسيكي',
            'name_en' => 'Classic',
            'config_json' => ['hidden_sections' => ['summary']],
        ]);
        $partialVm = $renderer->viewModel($cv, $partialTemplate, false, 'en', true);
        $this->assertCount(1, $partialVm['structured_sections']);
        $this->assertSame('skills', $partialVm['structured_sections'][0]['key']);
    }

    public function test_b33_bilingual_language_override_uses_resolved_markdown_instead_of_stale_default(): void
    {
        $renderer = app(CvTemplateRenderer::class);
        $bodyMarkdown = new ReflectionMethod($renderer, 'bodyMarkdown');
        $bodyMarkdown->setAccessible(true);

        $template = new CvTemplate([
            'slug' => 'ats-classic-professional',
            'renderer_key' => 'classic_rtl',
            'name_ar' => 'كلاسيكي',
            'name_en' => 'Classic',
            'config_json' => [],
        ]);

        // Direction 1: AR GeneratedCv overridden to EN.
        $arCv = new GeneratedCv([
            'full_name' => 'Tariq Mansour',
            'language' => 'ar',
            'generated_markdown' => "## الملخص المهني\nملخص عربي قديم فقط\n\n## المهارات\nمهارة عربية",
            'document' => [
                'summary' => ['ar' => 'ملخص عربي محدث', 'en' => 'Fresh English summary text'],
                'skills' => [
                    ['name' => ['ar' => 'بايثون', 'en' => 'Python']],
                ],
            ],
        ]);

        $enBody = (string) $bodyMarkdown->invoke($renderer, $arCv, $arCv->cvDocument()->resolve('en'), 'en');
        $this->assertStringContainsString('Fresh English summary text', $enBody);
        $this->assertStringContainsString('Python', $enBody);
        $this->assertStringNotContainsString('ملخص عربي قديم فقط', $enBody);
        $this->assertStringNotContainsString('مهارة عربية', $enBody);

        $enVm = $renderer->viewModel($arCv, $template, false, 'en', true);
        $this->assertStringContainsString('Fresh English summary text', (string) $enVm['contentHtml']);
        $this->assertStringNotContainsString('ملخص عربي قديم فقط', (string) $enVm['contentHtml']);

        // Same-language render retains generated_markdown.
        $arBody = (string) $bodyMarkdown->invoke($renderer, $arCv, $arCv->cvDocument()->resolve('ar'), 'ar');
        $this->assertStringContainsString('ملخص عربي قديم فقط', $arBody);

        // Direction 2: EN GeneratedCv overridden to AR.
        $enCv = new GeneratedCv([
            'full_name' => 'Sara Al-Harbi',
            'language' => 'en',
            'generated_markdown' => "## Professional Summary\nStale English markdown body",
            'document' => [
                'summary' => ['ar' => 'ملخص عربي جديد بالكامل', 'en' => 'Old English doc summary'],
                'skills' => [
                    ['name' => ['ar' => 'لارافيل', 'en' => 'Laravel']],
                ],
            ],
        ]);

        $arOverrideBody = (string) $bodyMarkdown->invoke($renderer, $enCv, $enCv->cvDocument()->resolve('ar'), 'ar');
        $this->assertStringContainsString('ملخص عربي جديد بالكامل', $arOverrideBody);
        $this->assertStringContainsString('لارافيل', $arOverrideBody);
        $this->assertStringNotContainsString('Stale English markdown body', $arOverrideBody);

        // Fallback: if overridden language has empty resolved markdown, retain generated_markdown.
        $emptyDocCv = new GeneratedCv([
            'full_name' => 'Fallback User',
            'language' => 'ar',
            'generated_markdown' => "## الملخص المهني\nملخص احتياطي",
            'document' => [],
        ]);
        $fallbackBody = (string) $bodyMarkdown->invoke($renderer, $emptyDocCv, $emptyDocCv->cvDocument()->resolve('en'), 'en');
        $this->assertStringContainsString('ملخص احتياطي', $fallbackBody);
    }

    private function createTypstShim(string $stateFile): string
    {
        $dir = $this->tempPath('typst-shim-'.Str::uuid()->toString());
        mkdir($dir, 0755, true);

        $workerScript = $dir.DIRECTORY_SEPARATOR.'worker.php';
        $phpCode = <<<'PHP'
<?php
$argvList = $_SERVER['argv'] ?? [];
$stdin = stream_get_contents(STDIN);
file_put_contents(%STATE_FILE%, json_encode([
    'argv' => $argvList,
    'stdin' => (string) $stdin,
]));
fwrite(STDOUT, "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
exit(0);
PHP;
        $phpCode = str_replace('%STATE_FILE%', var_export($stateFile, true), $phpCode);
        file_put_contents($workerScript, $phpCode);

        if ('\\' === DIRECTORY_SEPARATOR) {
            $shimPath = $dir.DIRECTORY_SEPARATOR.'typst-shim.cmd';
            $cmd = '@echo off'."\r\n".'"'.PHP_BINARY.'" -d display_startup_errors=0 -d display_errors=0 "'.$workerScript.'" %*'."\r\n";
            file_put_contents($shimPath, $cmd);

            return $shimPath;
        }

        $shimPath = $dir.DIRECTORY_SEPARATOR.'typst-shim';
        $sh = "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -d display_startup_errors=0 -d display_errors=0 '.escapeshellarg($workerScript).' "$@"'."\n";
        file_put_contents($shimPath, $sh);
        chmod($shimPath, 0755);

        return $shimPath;
    }

    private function tempPath(string $name): string
    {
        $path = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sirati-p0-'.$name;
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
