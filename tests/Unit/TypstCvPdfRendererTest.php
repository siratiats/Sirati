<?php

namespace Tests\Unit;

use App\Cv\CvDocument;
use App\Cv\ResolvedCvDocument;
use App\Services\Cv\TypstCvPdfRenderer;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Tests\TestCase;

class TypstCvPdfRendererTest extends TestCase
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

    public function test_escape_typst_neutralizes_adversarial_markup_code_and_file_include_injections(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $adversarialInputs = [
            '#include "/etc/passwd"',
            '#read("../.env")',
            '$100,000 + 25%',
            'C# / .NET_Core *Lead* <Admin> [2020~2026]',
            'email@siratie.com',
            '+966 50 123 4567',
            'مُهَنْدِس بَرْمَجِيَّات',
            'Trailing backslash C:\\Users\\Admin\\',
            "http://internal.local // injected comment\n= Injected Heading\n- Injected Bullet\n+ Injected Number\n/ Injected Term: value\n--- flag --release `raw_code()` /* block */",
        ];

        foreach ($adversarialInputs as $input) {
            $escaped = $renderer->escapeTypst($input);

            $this->assertNoUnescapedTypstMetacharacters($escaped, $input);
            $this->assertBalancedContentBlock('['.$escaped.']', $input);
            $this->assertSame(
                $this->expectedLogicalUnescaped($input),
                $this->unescapeTypstMarkup($escaped),
                'Round-trip unescape must preserve exact user text for: '.$input,
            );
        }

        // Tashkeel (combining harakat) must remain intact in exact codepoint sequence.
        $tashkeel = 'مُهَنْدِس بَرْمَجِيَّات أَوَّل';
        $this->assertSame($tashkeel, $renderer->escapeTypst($tashkeel));
    }

    public function test_escape_typst_holds_across_randomized_adversarial_fuzz_corpus(): void
    {
        $renderer = new TypstCvPdfRenderer;
        $random = new Randomizer(new Mt19937(20261206));

        $fragments = [
            '\\', '\\\\', '#', '#include', '#eval(', '$', '$$', '@', '@ref',
            '*', '**', '_', '__', '`', '```', '<', '>', '<label>', '[', ']', '][',
            '~', '=', '==', '-', '--', '---', '+', '/', '//', '///', '/*', '*/',
            '"', "'", "\n", "\r\n", '  - ', '  + ', '  / ', 'C#', 'F#', 'C++',
            'مُهَنْدِس', 'بَرْمَجِيَّات', 'الرياض', 'سيرتي', '٠٠٩٦٦',
            'user@domain.sa', 'https://siratie.com/path?x=1&y=2', '+966 55 000 1111',
        ];

        for ($iteration = 0; $iteration < 250; $iteration++) {
            $pieces = [];
            $count = $random->getInt(1, 14);
            for ($i = 0; $i < $count; $i++) {
                $pieces[] = $fragments[$random->getInt(0, count($fragments) - 1)];
            }
            $raw = implode('', $pieces);
            $escaped = $renderer->escapeTypst($raw);
            $context = "fuzz iteration {$iteration}";

            $this->assertNoUnescapedTypstMetacharacters($escaped, $context);
            $this->assertBalancedContentBlock('['.$escaped.']', $context);
            $this->assertSame(
                $this->expectedLogicalUnescaped($raw),
                $this->unescapeTypstMarkup($escaped),
                $context,
            );
        }
    }

    public function test_arabic_bidi_protects_ltr_tokens_without_mutating_arabic_or_tashkeel(): void
    {
        $renderer = new TypstCvPdfRenderer;

        $arabicLine = 'للتواصل عبر البريد email@siratie.com، أو الجوال +966 50 123 4567، أو الموقع https://siratie.com/in/dev؟ خبرة مُهَنْدِس بَرْمَجِيَّات.';
        $formatted = $renderer->formatText($arabicLine, 'ar');

        $this->assertStringContainsString('#text(dir: ltr)[email\\@siratie.com]،', $formatted);
        $this->assertStringContainsString('#text(dir: ltr)[\\+966 50 123 4567]،', $formatted);
        $this->assertStringContainsString('#text(dir: ltr)[https:\\/\\/siratie.com/in/dev]؟', $formatted);
        $this->assertStringContainsString('مُهَنْدِس بَرْمَجِيَّات', $formatted);
        $this->assertBalancedTypstDocument($formatted, 'formatted RTL paragraph');

        // English documents do not wrap tokens in redundant RTL isolation blocks.
        $englishFormatted = $renderer->formatText('Contact email@siratie.com or +966 50 123 4567.', 'en');
        $this->assertStringNotContainsString('#text(dir: ltr)', $englishFormatted);
        $this->assertStringContainsString('email\\@siratie.com', $englishFormatted);
    }

    public function test_all_six_templates_render_distinct_valid_typst_in_arabic_and_english_with_and_without_watermark(): void
    {
        $renderer = new TypstCvPdfRenderer;
        $slugs = [
            'ats-classic-professional',
            'ats-modern-minimalist',
            'ats-executive-compact',
            'ats-technical-split',
            'ats-creative-accent',
            'ats-corporate-formal',
        ];

        $this->assertSame($slugs, array_keys(TypstCvPdfRenderer::TEMPLATE_PROFILES));

        foreach (['ar', 'en'] as $language) {
            $doc = $this->adversarialResolvedDocument($language);
            $outputsBySlug = [];

            foreach ($slugs as $slug) {
                $cleanSource = $renderer->renderTypstSource($doc, $slug, $language, watermark: false);
                $watermarkedSource = $renderer->renderTypstSource($doc, $slug, $language, watermark: true);

                if ($language === 'ar') {
                    $this->assertStringContainsString(
                        '#set text(lang: "ar", dir: rtl, font: ("IBM Plex Sans Arabic", "Amiri", "Noto Naskh Arabic", "DejaVu Sans"))',
                        $cleanSource,
                        "{$slug} [ar] font/dir header",
                    );
                    $this->assertStringContainsString('#text(dir: ltr)[email\\@siratie.com]', $cleanSource);
                    $this->assertStringContainsString('#text(dir: ltr)[\\+966 50 123 4567]', $cleanSource);
                    $this->assertStringContainsString('مُهَنْدِس بَرْمَجِيَّات', $cleanSource);
                    $this->assertStringContainsString('معاينة سيرتي · للاطلاع فقط', $watermarkedSource);
                    $this->assertStringNotContainsString('معاينة سيرتي · للاطلاع فقط', $cleanSource);
                } else {
                    $this->assertStringContainsString(
                        '#set text(lang: "en", dir: ltr, font: ("Liberation Sans", "IBM Plex Sans Arabic", "DejaVu Sans"))',
                        $cleanSource,
                        "{$slug} [en] font/dir header",
                    );
                    $this->assertStringContainsString('SIRATI PREVIEW · FOR EVALUATION ONLY', $watermarkedSource);
                    $this->assertStringNotContainsString('SIRATI PREVIEW · FOR EVALUATION ONLY', $cleanSource);
                }

                // Adversarial strings must never survive as raw unescaped directives.
                $this->assertDoesNotMatchRegularExpression('/(?<!\\\\)#include\b/', $cleanSource);
                $this->assertStringContainsString('\\#include "/etc/passwd"', $cleanSource);
                $this->assertStringContainsString('\\$100,000 + 25%', $cleanSource);
                if ($language === 'ar') {
                    $this->assertStringContainsString(
                        '#text(dir: ltr)[C\\#] \\/ #text(dir: ltr)[.NET\\_Core] \\*Lead\\* \\<Admin\\> \\[2020\\~2026\\]',
                        $cleanSource,
                    );
                } else {
                    $this->assertStringContainsString('C\\# / .NET\\_Core \\*Lead\\* \\<Admin\\> \\[2020\\~2026\\]', $cleanSource);
                }

                $this->assertBalancedTypstDocument($cleanSource, "{$slug} [{$language}] clean");
                $this->assertBalancedTypstDocument($watermarkedSource, "{$slug} [{$language}] watermarked");

                // Strip the comment line so pairwise uniqueness proves genuine styling differences, not just the comment.
                $outputsBySlug[$slug] = (string) preg_replace('/^\/\/.*\R/u', '', $cleanSource);
            }

            // Every pair among the 6 templates must have distinct typographic styling.
            for ($i = 0; $i < count($slugs); $i++) {
                for ($j = $i + 1; $j < count($slugs); $j++) {
                    $this->assertNotSame(
                        $outputsBySlug[$slugs[$i]],
                        $outputsBySlug[$slugs[$j]],
                        "Templates {$slugs[$i]} and {$slugs[$j]} must have distinct Typst styling in {$language}.",
                    );
                }
            }
        }
    }

    public function test_compile_runs_process_with_empty_sandbox_root_and_cleans_up_on_success_and_failure(): void
    {
        $renderer = new TypstCvPdfRenderer;
        $doc = $this->adversarialResolvedDocument('ar');
        $stateFile = $this->tempPath('typst-probe-state.json');

        $shim = $this->createTypstShim(
            mode: 'success',
            stateFile: $stateFile,
        );

        config([
            'services.typst.enabled' => true,
            'services.typst.binary' => $shim,
            'services.typst.timeout' => 5,
        ]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        $this->assertTrue(TypstCvPdfRenderer::isAvailable());

        $pdfBytes = $renderer->renderPdf($doc, 'ats-technical-split', 'ar', watermark: false);
        $this->assertStringStartsWith('%PDF-1.7', $pdfBytes);
        $this->assertFileExists($stateFile);

        /** @var array{argv: list<string>, root_dir: string, root_existed: bool, root_entries: list<string>, stdin_len: int} $recorded */
        $recorded = json_decode((string) file_get_contents($stateFile), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('compile', $recorded['argv'][1] ?? null);
        $this->assertContains('--root', $recorded['argv']);
        $this->assertTrue($recorded['root_existed'], 'Sandbox --root directory must exist during compilation.');
        $this->assertSame([], $recorded['root_entries'], 'Sandbox --root directory must be completely empty during compilation.');
        $this->assertGreaterThan(200, $recorded['stdin_len']);
        $this->assertDirectoryDoesNotExist($recorded['root_dir'], 'Sandbox --root directory must be deleted after compilation.');

        // Now verify cleanup in `finally` when the Typst binary fails mid-compile.
        $failStateFile = $this->tempPath('typst-fail-state.json');
        $failingShim = $this->createTypstShim(
            mode: 'fail',
            stateFile: $failStateFile,
        );

        config(['services.typst.binary' => $failingShim]);
        TypstCvPdfRenderer::clearAvailabilityCache();

        try {
            $renderer->renderPdf($doc, 'ats-classic-professional', 'en');
            $this->fail('Expected RuntimeException when Typst exits non-zero.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Typst compilation failed', $e->getMessage());
        }

        /** @var array{root_dir: string, root_existed: bool} $failRecorded */
        $failRecorded = json_decode((string) file_get_contents($failStateFile), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($failRecorded['root_existed']);
        $this->assertDirectoryDoesNotExist($failRecorded['root_dir'], 'Sandbox --root directory must be cleaned up even on failure.');
    }

    public function test_section_headings_are_emitted_when_leading_tag_groups_or_certifications_are_empty(): void
    {
        $renderer = new TypstCvPdfRenderer;

        foreach (['en', 'ar'] as $language) {
            $doc = $this->adversarialResolvedDocument($language);
            $skillsHeading = $language === 'en' ? 'Technical Skills' : 'المهارات التقنية';
            $certsHeading = $language === 'en' ? 'Professional Certifications' : 'الشهادات المهنية';
            $expectedSkillsHeading = $language === 'en' ? mb_strtoupper($skillsHeading, 'UTF-8') : $skillsHeading;
            $expectedCertsHeading = $language === 'en' ? mb_strtoupper($certsHeading, 'UTF-8') : $certsHeading;

            foreach ([1, 2, 3] as $leadingEmptyCount) {
                $emptyGroups = array_fill(0, $leadingEmptyCount, [
                    'category' => 'Empty Category',
                    'items' => ['', '   '],
                ]);
                $emptyCerts = array_fill(0, $leadingEmptyCount, [
                    'title' => '   ',
                    'subtitle' => '',
                    'date_range' => '',
                    'description' => ' ',
                ]);

                $arrangedSections = [
                    [
                        'id' => 'skills',
                        'key' => 'skills',
                        'type' => 'tags',
                        'title' => $skillsHeading,
                        'groups' => [
                            ...$emptyGroups,
                            ['category' => 'Backend', 'items' => ['PHP', 'Laravel']],
                            ['category' => 'Systems', 'items' => ['Rust', 'Typst']],
                        ],
                    ],
                    [
                        'id' => 'certifications',
                        'key' => 'certifications',
                        'type' => 'entries',
                        'title' => $certsHeading,
                        'entries' => [
                            ...$emptyCerts,
                            [
                                'title' => 'CKA Kubernetes',
                                'subtitle' => 'CNCF',
                                'date_range' => '2025',
                                'description' => '',
                            ],
                            [
                                'title' => 'AWS DevOps',
                                'subtitle' => 'Amazon',
                                'date_range' => '2024',
                                'description' => '',
                            ],
                        ],
                    ],
                ];

                $source = $renderer->renderTypstSource(
                    document: $doc,
                    template: 'ats-classic-professional',
                    language: $language,
                    watermark: false,
                    arrangedSections: $arrangedSections,
                );

                $this->assertSame(
                    1,
                    substr_count($source, $expectedSkillsHeading),
                    "Skills heading must appear once with {$leadingEmptyCount} leading empty groups [{$language}].",
                );
                $this->assertSame(
                    1,
                    substr_count($source, $expectedCertsHeading),
                    "Certifications heading must appear once with {$leadingEmptyCount} leading empty entries [{$language}].",
                );
                $this->assertLessThan(
                    strpos($source, 'Backend'),
                    strpos($source, $expectedSkillsHeading),
                    "Skills heading must precede first non-empty group [{$language}].",
                );
                $this->assertLessThan(
                    strpos($source, 'CKA Kubernetes'),
                    strpos($source, $expectedCertsHeading),
                    "Certifications heading must precede first non-empty entry [{$language}].",
                );
                $this->assertBalancedTypstDocument($source, "leading-empty-{$leadingEmptyCount}-{$language}");
            }

            // When all groups and certification entries are empty, no dangling heading should be emitted.
            $allEmptySource = $renderer->renderTypstSource(
                document: $doc,
                template: 'ats-classic-professional',
                language: $language,
                watermark: false,
                arrangedSections: [
                    [
                        'id' => 'skills',
                        'key' => 'skills',
                        'type' => 'tags',
                        'title' => $skillsHeading,
                        'groups' => [
                            ['category' => 'Empty 1', 'items' => []],
                            ['category' => 'Empty 2', 'items' => ['   ']],
                        ],
                    ],
                    [
                        'id' => 'certifications',
                        'key' => 'certifications',
                        'type' => 'entries',
                        'title' => $certsHeading,
                        'entries' => [
                            ['title' => '', 'subtitle' => '', 'date_range' => '', 'description' => ''],
                            ['title' => '  ', 'subtitle' => ' ', 'date_range' => '', 'description' => ''],
                        ],
                    ],
                ],
            );

            $this->assertStringNotContainsString($expectedSkillsHeading, $allEmptySource);
            $this->assertStringNotContainsString($expectedCertsHeading, $allEmptySource);
            $this->assertBalancedTypstDocument($allEmptySource, "all-empty-{$language}");
        }
    }

    public function test_typst_layout_enforces_clean_section_and_entry_spacing_hierarchy_across_all_templates(): void
    {
        $renderer = new TypstCvPdfRenderer;

        foreach (['en', 'ar'] as $language) {
            $doc = CvDocument::fromArray([
                'schema_version' => 1,
                'export_language' => $language,
                'personal' => [
                    'full_name' => ['ar' => 'سارة القحطاني', 'en' => 'Sara Al-Qahtani'],
                    'headline' => ['ar' => 'مهندسة برمجيات أولى', 'en' => 'Senior Software Engineer'],
                    'email' => 'sara@example.com',
                    'phone' => '+966501234567',
                    'location' => ['ar' => 'الرياض', 'en' => 'Riyadh'],
                ],
                'summary' => [
                    'ar' => 'ملخص مهني واضح ومتكامل.',
                    'en' => 'Clear and concise professional summary.',
                ],
                'skills' => [
                    ['name' => ['ar' => 'Laravel', 'en' => 'Laravel'], 'category' => ['ar' => 'الواجهات الخلفية', 'en' => 'Backend']],
                    ['name' => ['ar' => 'React', 'en' => 'React'], 'category' => ['ar' => 'الواجهات الأمامية', 'en' => 'Frontend']],
                ],
                'experience' => [
                    [
                        'title' => ['ar' => 'مهندسة برمجيات أولى', 'en' => 'Senior Software Engineer'],
                        'company' => ['ar' => 'شركة أ', 'en' => 'Company A'],
                        'location' => ['ar' => 'الخبر', 'en' => 'Khobar'],
                        'start_date' => '2023-09',
                        'is_current' => true,
                        'bullets' => [
                            ['ar' => 'تصميم معمارية النظام.', 'en' => 'Designed system architecture.'],
                            ['ar' => 'قيادة فريق التطوير.', 'en' => 'Led engineering delivery.'],
                        ],
                    ],
                    [
                        'title' => ['ar' => 'مطورة برمجيات', 'en' => 'Software Developer'],
                        'company' => ['ar' => 'شركة ب', 'en' => 'Company B'],
                        'location' => ['ar' => 'الرياض', 'en' => 'Riyadh'],
                        'start_date' => '2021-01',
                        'end_date' => '2023-08',
                        'bullets' => [
                            ['ar' => 'بناء واجهات برمجية.', 'en' => 'Built REST APIs.'],
                        ],
                    ],
                ],
                'education' => [
                    [
                        'degree' => ['ar' => 'بكالوريوس نظم المعلومات', 'en' => 'B.Sc. in Information Systems'],
                        'institution' => ['ar' => 'جامعة الملك سعود', 'en' => 'King Saud University'],
                        'start_date' => '2016',
                        'end_date' => '2020',
                    ],
                ],
                'languages' => [
                    ['name' => ['ar' => 'العربية', 'en' => 'Arabic'], 'level' => ['ar' => 'متقدم', 'en' => 'Advanced']],
                    ['name' => ['ar' => 'الإنجليزية', 'en' => 'English'], 'level' => ['ar' => 'متوسط', 'en' => 'Intermediate']],
                ],
            ])->resolve($language);

            foreach (TypstCvPdfRenderer::TEMPLATE_PROFILES as $slug => $profile) {
                $sectionGapPt = (float) rtrim((string) $profile['section_gap'], 'pt');
                $entryGapPt = (float) rtrim((string) $profile['entry_gap'], 'pt');
                $this->assertGreaterThan(
                    $entryGapPt,
                    $sectionGapPt,
                    "{$slug}: section_gap ({$sectionGapPt}pt) must exceed entry_gap ({$entryGapPt}pt).",
                );
                $this->assertGreaterThan(
                    2.5,
                    $entryGapPt,
                    "{$slug}: entry_gap ({$entryGapPt}pt) must exceed intra-entry header stack spacing (2.5pt).",
                );

                $source = $renderer->renderTypstSource($doc, $slug, $language, watermark: false);
                $this->assertBalancedTypstDocument($source, "{$slug} [{$language}] spacing invariants");

                // Explicit paragraph spacing prevents Typst's 1.2em default from inflating intra-block gaps.
                $this->assertStringContainsString('spacing: 0.55em', $source, "{$slug} [{$language}]");

                // No `#v(...)`, standalone `#line(...)`, or `#stack(...)` (which shrinks/misaligns centered & 1fr children).
                $this->assertStringNotContainsString('#v(', $source, "{$slug} [{$language}] must not use #v() hacks");
                $this->assertStringNotContainsString('#line(', $source, "{$slug} [{$language}] must use block stroke instead of #line()");
                $this->assertStringNotContainsString('#stack(', $source, "{$slug} [{$language}] must use full-width blocks instead of #stack()");

                // Every section heading block must be emitted at column 0 (never nested inside an outer #block
                // that would collapse its `above: <section_gap>` margin).
                $headingPattern = '/^#block\(width: 100%, sticky: true, above: '.preg_quote((string) $profile['section_gap'], '/').', below: 5pt,/m';
                $headingCount = preg_match_all($headingPattern, $source);
                $this->assertSame(
                    5,
                    $headingCount,
                    "{$slug} [{$language}]: all 5 sections must emit top-level sticky headings with explicit section_gap.",
                );

                // First experience entry follows its section heading with `above: 0pt`;
                // subsequent entries separate cleanly with `above: <entry_gap>` and tight 2.5pt role-to-company block spacing.
                $this->assertStringContainsString(
                    '#block(width: 100%, breakable: false, sticky: true, above: 0pt, below: 3.5pt)[',
                    $source,
                    "{$slug} [{$language}] first entry header",
                );
                $this->assertStringContainsString(
                    '#block(width: 100%, breakable: false, sticky: true, above: '.$profile['entry_gap'].', below: 3.5pt)[',
                    $source,
                    "{$slug} [{$language}] subsequent entry header",
                );
                $this->assertStringContainsString(
                    '#block(width: 100%, above: 0pt, below: 2.5pt)[#grid(',
                    $source,
                    "{$slug} [{$language}] tight full-width role-to-company block spacing",
                );
            }

            // Edge case: leading empty entries in experience/education must not shift first-entry spacing
            // and all-empty sections must never emit dangling headings.
            $edgeSource = $renderer->renderTypstSource(
                document: $doc,
                template: 'ats-classic-professional',
                language: $language,
                watermark: false,
                arrangedSections: [
                    [
                        'id' => 'experience',
                        'key' => 'experience',
                        'type' => 'entries',
                        'title' => 'Experience',
                        'entries' => [
                            ['title' => '', 'subtitle' => '', 'location' => '', 'date_range' => '', 'description' => '', 'bullets' => []],
                            ['title' => 'Lead Engineer', 'subtitle' => 'Acme', 'location' => 'Riyadh', 'date_range' => '2024', 'description' => '', 'bullets' => ['Shipped v2']],
                        ],
                    ],
                    [
                        'id' => 'education',
                        'key' => 'education',
                        'type' => 'entries',
                        'title' => 'Education',
                        'entries' => [
                            ['title' => '', 'subtitle' => '', 'date_range' => '', 'description' => ''],
                        ],
                    ],
                ],
            );
            $this->assertBalancedTypstDocument($edgeSource, "leading-empty-entries-{$language}");
            $this->assertStringContainsString('#block(width: 100%, breakable: false, sticky: true, above: 0pt, below: 3.5pt)[', $edgeSource);
            $this->assertStringNotContainsString('EDUCATION', $edgeSource);
            $this->assertStringNotContainsString('Education', $edgeSource);
        }
    }

    private function adversarialResolvedDocument(string $language): ResolvedCvDocument
    {
        $isAr = $language === 'ar';

        $cvDocument = CvDocument::fromArray([
            'schema_version' => 1,
            'export_language' => $language,
            'personal' => [
                'full_name' => [
                    'ar' => 'مُهَنْدِس بَرْمَجِيَّات "خالد" آل سعود',
                    'en' => 'Khaled "Lead" Al-Saud',
                ],
                'headline' => [
                    'ar' => 'مُهَنْدِس بَرْمَجِيَّات | C# / .NET_Core *Lead* <Admin> [2020~2026]',
                    'en' => 'C# / .NET_Core *Lead* <Admin> [2020~2026]',
                ],
                'email' => 'email@siratie.com',
                'phone' => '+966 50 123 4567',
                'linkedin' => 'https://linkedin.com/in/sirati-dev',
                'location' => [
                    'ar' => 'الرياض، المملكة العربية السعودية',
                    'en' => 'Riyadh, Saudi Arabia',
                ],
            ],
            'summary' => [
                'ar' => 'خبير أمن أنظمة (#include "/etc/passwd") حقق وفورات $100,000 + 25% وتواصل عبر email@siratie.com أو +966 50 123 4567.',
                'en' => 'hardened pipelines against #include "/etc/passwd", delivering $100,000 + 25% savings across C# / .NET_Core *Lead* <Admin> [2020~2026].',
            ],
            'experience' => [
                [
                    'title' => [
                        'ar' => 'كبير مُهَنْدِس بَرْمَجِيَّات C#',
                        'en' => 'Principal C# / .NET_Core Engineer',
                    ],
                    'company' => [
                        'ar' => 'شركة التقنية المتقدمة',
                        'en' => 'Advanced Tech Co',
                    ],
                    'location' => [
                        'ar' => 'الرياض',
                        'en' => 'Riyadh',
                    ],
                    'start_date' => '2021-01',
                    'is_current' => true,
                    'bullets' => [
                        [
                            'ar' => 'منع ثغرات #include "/etc/passwd" وتحقيق عائد $100,000 + 25%.',
                            'en' => 'Blocked #include "/etc/passwd" vectors and saved $100,000 + 25%.',
                        ],
                        [
                            'ar' => 'قيادة منصة C# / .NET_Core *Lead* <Admin> [2020~2026] عبر https://siratie.com.',
                            'en' => 'Scaled C# / .NET_Core *Lead* <Admin> [2020~2026] via https://siratie.com.',
                        ],
                    ],
                    'narrative' => [
                        'ar' => $isAr ? 'مسؤول عن هندسة الأنظمة الحرجة.' : '',
                        'en' => ! $isAr ? 'Owned mission-critical platform architecture.' : '',
                    ],
                ],
            ],
            'education' => [
                [
                    'degree' => ['ar' => 'بكالوريوس علوم الحاسب', 'en' => 'BSc Computer Science'],
                    'field' => ['ar' => 'أمن المعلومات', 'en' => 'Information Security'],
                    'institution' => ['ar' => 'جامعة الملك سعود', 'en' => 'King Saud University'],
                    'start_date' => '2016',
                    'end_date' => '2020',
                    'narrative' => ['ar' => 'مرتبة الشرف الأولى', 'en' => 'First Class Honors'],
                ],
            ],
            'skills' => [
                ['name' => ['ar' => 'C#', 'en' => 'C#'], 'category' => ['ar' => 'لغات', 'en' => 'Languages']],
                ['name' => ['ar' => '.NET_Core', 'en' => '.NET_Core'], 'category' => ['ar' => 'أطر عمل', 'en' => 'Frameworks']],
                ['name' => ['ar' => 'Rust *Typst*', 'en' => 'Rust *Typst*'], 'category' => ['ar' => 'أدوات', 'en' => 'Tooling']],
            ],
            'certifications' => [
                [
                    'name' => ['ar' => 'AWS Solutions Architect <Pro>', 'en' => 'AWS Solutions Architect <Pro>'],
                    'issuer' => ['ar' => 'Amazon Web Services', 'en' => 'Amazon Web Services'],
                    'date' => '2024-05',
                    'narrative' => ['ar' => 'اعتماد سحابي', 'en' => 'Cloud certification'],
                ],
            ],
            'languages' => [
                ['name' => ['ar' => 'العربية', 'en' => 'Arabic'], 'level' => ['ar' => 'اللغة الأم', 'en' => 'Native']],
                ['name' => ['ar' => 'الإنجليزية', 'en' => 'English'], 'level' => ['ar' => 'طليق (C2)', 'en' => 'Fluent (C2)']],
            ],
            'projects' => [
                [
                    'name' => ['ar' => 'محرك PDF فائق السرعة', 'en' => 'Ultra-Fast PDF Engine'],
                    'url' => 'https://github.com/sirati/typst-engine',
                    'description' => ['ar' => 'توليد ملفات PDF آمنة.', 'en' => 'Sandboxed PDF generation.'],
                    'bullets' => [
                        ['ar' => 'زمن استجابة أقل من 25ms.', 'en' => 'Sub-25ms p95 compile latency.'],
                    ],
                ],
            ],
        ]);

        return $cvDocument->resolve($language);
    }

    /**
     * Assert that zero unescaped Typst markup metacharacters exist in `$escaped`.
     */
    private function assertNoUnescapedTypstMetacharacters(string $escaped, string $context): void
    {
        $specials = ['#', '$', '@', '*', '_', '`', '<', '>', '[', ']', '~', '='];
        $len = strlen($escaped);

        for ($i = 0; $i < $len; $i++) {
            $ch = $escaped[$i];
            if (! in_array($ch, $specials, true)) {
                continue;
            }

            $backslashes = 0;
            for ($j = $i - 1; $j >= 0 && $escaped[$j] === '\\'; $j--) {
                $backslashes++;
            }

            $this->assertSame(
                1,
                $backslashes % 2,
                "Unescaped Typst metacharacter '{$ch}' at byte {$i} ({$context}): {$escaped}",
            );
        }

        // Also assert no unescaped `//` or `--`, and no line starts with unescaped `-`, `+`, `/`.
        foreach (explode("\n", $escaped) as $lineIdx => $line) {
            $trimmed = ltrim($line, " \t");
            if ($trimmed !== '' && in_array($trimmed[0], ['-', '+', '/'], true)) {
                $this->fail("Line {$lineIdx} starts with unescaped '{$trimmed[0]}' ({$context}): {$line}");
            }

            for ($i = 0, $n = strlen($line) - 1; $i < $n; $i++) {
                $pair = $line[$i].$line[$i + 1];
                if ($pair === '//' || $pair === '--') {
                    $bs = 0;
                    for ($j = $i - 1; $j >= 0 && $line[$j] === '\\'; $j--) {
                        $bs++;
                    }
                    $this->assertSame(1, $bs % 2, "Unescaped '{$pair}' on line {$lineIdx} ({$context}): {$line}");
                }
            }
        }
    }

    /**
     * Verify `[...]` content block stays open until its final byte and closes cleanly at the end.
     */
    private function assertBalancedContentBlock(string $block, string $context): void
    {
        $this->assertStringStartsWith('[', $block);
        $this->assertStringEndsWith(']', $block);

        $depth = 0;
        $len = strlen($block);
        for ($i = 0; $i < $len; $i++) {
            $ch = $block[$i];
            if ($ch === '\\') {
                $i++; // Skip escaped byte

                continue;
            }
            if ($ch === '[') {
                $depth++;
            } elseif ($ch === ']') {
                $depth--;
                if ($i < $len - 1) {
                    $this->assertGreaterThan(0, $depth, "Premature content block closure at byte {$i} ({$context})");
                }
            }
        }

        $this->assertSame(0, $depth, "Unbalanced content block depth {$depth} ({$context})");
    }

    /**
     * Lex the entire generated `.typ` source to verify balanced quotes, `(...)`, and `[...]`.
     */
    private function assertBalancedTypstDocument(string $source, string $context): void
    {
        $stack = [];
        $inString = false;
        $inLineComment = false;
        $len = strlen($source);

        for ($i = 0; $i < $len; $i++) {
            $ch = $source[$i];

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }

                continue;
            }

            if ($inString) {
                if ($ch === '\\') {
                    $i++;

                    continue;
                }
                if ($ch === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($ch === '\\') {
                $i++;

                continue;
            }

            if ($ch === '/' && ($i + 1 < $len) && $source[$i + 1] === '/') {
                $inLineComment = true;
                $i++;

                continue;
            }

            if ($ch === '"') {
                $inString = true;

                continue;
            }

            if ($ch === '[' || $ch === '(') {
                $stack[] = $ch;
            } elseif ($ch === ']') {
                $open = array_pop($stack);
                $this->assertSame('[', $open, "Mismatched ']' at byte {$i} in {$context}");
            } elseif ($ch === ')') {
                $open = array_pop($stack);
                $this->assertSame('(', $open, "Mismatched ')' at byte {$i} in {$context}");
            }
        }

        $this->assertFalse($inString, "Unclosed string literal in {$context}");
        $this->assertSame([], $stack, 'Unclosed delimiters in '.$context.': '.implode('', $stack));
    }

    private function unescapeTypstMarkup(string $escaped): string
    {
        $out = '';
        $len = strlen($escaped);
        for ($i = 0; $i < $len; $i++) {
            if ($escaped[$i] === '\\' && $i + 1 < $len) {
                $out .= $escaped[$i + 1];
                $i++;

                continue;
            }
            $out .= $escaped[$i];
        }

        return $out;
    }

    private function expectedLogicalUnescaped(string $raw): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $normalized);
    }

    private function createTypstShim(string $mode, string $stateFile): string
    {
        $dir = $this->tempPath('typst-shim-'.Str::uuid()->toString());
        mkdir($dir, 0755, true);

        $workerScript = $dir.DIRECTORY_SEPARATOR.'worker.php';
        $phpCode = <<<'PHP'
<?php
$argvList = $_SERVER['argv'] ?? [];
$rootIdx = array_search('--root', $argvList, true);
$rootDir = ($rootIdx !== false && isset($argvList[$rootIdx + 1])) ? $argvList[$rootIdx + 1] : '';
$rootExisted = $rootDir !== '' && is_dir($rootDir);
$entries = [];
if ($rootExisted) {
    foreach (scandir($rootDir) ?: [] as $e) {
        if ($e !== '.' && $e !== '..') {
            $entries[] = $e;
        }
    }
}
$stdin = stream_get_contents(STDIN);
file_put_contents(%STATE_FILE%, json_encode([
    'argv' => $argvList,
    'root_dir' => $rootDir,
    'root_existed' => $rootExisted,
    'root_entries' => $entries,
    'stdin_len' => strlen((string) $stdin),
]));
if (%MODE% === 'fail') {
    fwrite(STDERR, "simulated typst compiler error\n");
    exit(1);
}
fwrite(STDOUT, "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
exit(0);
PHP;

        $phpCode = str_replace(
            ['%STATE_FILE%', '%MODE%'],
            [var_export($stateFile, true), var_export($mode, true)],
            $phpCode,
        );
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
        $path = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'sirati-unit-'.$name;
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
