<?php

namespace Tests\Feature;

use App\Models\CvTemplate;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Cv\CvMarkdownRenderer;
use App\Services\CvTemplateRenderer;
use App\Support\ArabicPdfText;
use Database\Seeders\CvTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Smalot\PdfParser\Parser as PdfParser;
use SplFileInfo;
use Tests\TestCase;

class CvPdfRenderingTest extends TestCase
{
    use RefreshDatabase;

    public function test_classic_template_renders_contacts_and_omits_stray_separators(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('en', [
            'email' => 'candidate@example.com',
            'phone' => null,
            'linkedin' => null,
            'location' => null,
        ]);

        $html = app(CvTemplateRenderer::class)->renderHtml($cv, $template->slug);

        $this->assertStringContainsString('candidate@example.com', $html);
        $this->assertMatchesRegularExpression(
            '/<div class="contact">\s*<span class="contact-item"><a href="mailto:candidate@example\.com">candidate@example\.com<\/a><\/span>\s*<\/div>/',
            $html,
        );
        $this->assertStringNotContainsString('<span class="contact-separator">', $html);
    }

    public function test_classic_template_contains_all_present_contact_values(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('en');

        $html = app(CvTemplateRenderer::class)->renderHtml($cv, $template->slug);

        $this->assertStringContainsString('candidate@example.com', $html);
        $this->assertStringContainsString('+966500000000', $html);
        $this->assertStringContainsString('linkedin.com/in/candidate', $html);
        $this->assertStringContainsString('Riyadh', $html);
        $this->assertStringContainsString('<h2 class="section-title">Professional Experience</h2>', $html);
        $this->assertStringContainsString('Built APIs', $html);
    }

    public function test_renderer_strips_duplicate_identity_block_from_body_markdown(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('en', [
            'generated_markdown' => "# Ahmed Ali\nSoftware Developer\n"
                ."candidate@example.com | +966500000000 | linkedin.com/in/candidate | Riyadh\n\n"
                ."## Experience\n\n- Built APIs",
        ]);

        $renderer = app(CvTemplateRenderer::class);
        $html = $renderer->renderHtml($cv, $template->slug);
        $contentHtml = (string) data_get($renderer->viewModel($cv, $template), 'contentHtml');

        $this->assertSame(1, substr_count($html, '<h1 class="name">Ahmed Ali</h1>'));
        $this->assertSame(1, substr_count(strip_tags($html), 'candidate@example.com'));
        $this->assertStringNotContainsString('candidate@example.com', $contentHtml);
        $this->assertStringStartsWith('<h2>Experience</h2>', trim($contentHtml));
        $this->assertStringNotContainsString('<h1>Ahmed Ali</h1>', $contentHtml);
    }

    public function test_arabic_template_preserves_latin_contacts_and_shapes_mixed_location(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('ar', [
            'email' => 'salem@example.com',
            'phone' => '+966500000000',
            'linkedin' => 'https://linkedin.com/in/salem',
            'location' => 'الرياض, Saudi Arabia',
        ]);

        $html = app(CvTemplateRenderer::class)->renderHtml($cv, $template->slug);

        $this->assertStringContainsString('salem@example.com', $html);
        $this->assertStringContainsString('+966500000000', $html);
        $this->assertStringContainsString('https://linkedin.com/in/salem', $html);
        $this->assertStringNotContainsString('moc.elpmaxe@melas', $html);
        $this->assertStringNotContainsString('melas/ni/moc.nideknil', $html);
        $this->assertStringContainsString('الرياض', $html);
        $this->assertStringContainsString('Saudi Arabia', $html);
        $this->assertStringNotContainsString('الرياض, Saudi Arabia', $html);
        $this->assertNotSame('', trim((string) data_get(
            app(CvTemplateRenderer::class)->viewModel($cv, $template),
            'sections.generated_markdown',
        )));
    }

    public function test_arabic_ats_label_is_shaped_in_the_view_model(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('ar');
        $renderer = app(CvTemplateRenderer::class);
        $expected = app(CvMarkdownRenderer::class)->shapeText('نتيجة ATS', 'ar');

        $viewModel = $renderer->viewModel($cv, $template);
        $html = $renderer->renderHtml($cv, $template->slug);

        $this->assertSame($expected, data_get($viewModel, 'labels.ats_score'));
        $this->assertStringContainsString($expected, $html);
        $this->assertStringNotContainsString('نتيجة ATS', $html);
    }

    public function test_generated_cv_blade_templates_contain_no_arabic_literals(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(resource_path('views/generated-cvs')),
        );

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $contents = file_get_contents($file->getPathname());

            $this->assertIsString($contents);
            $this->assertDoesNotMatchRegularExpression(
                '/\p{Arabic}/u',
                $contents,
                $file->getPathname().' contains a hardcoded Arabic literal.',
            );
        }
    }

    public function test_arabic_bidi_fixture_renders_to_a_non_empty_pdf(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $markdown = file_get_contents(base_path('tests/Fixtures/arabic_cv_bidi.md'));

        $this->assertIsString($markdown);

        $response = app(CvTemplateRenderer::class)->downloadResponse(
            $this->cv('ar', ['generated_markdown' => $markdown]),
            $template->slug,
        );

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertGreaterThan(1000, strlen((string) $response->getContent()));
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
    }

    public function test_arabic_pdf_extraction_is_logical_and_machine_readable(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $markdown = file_get_contents(base_path('tests/Fixtures/arabic_cv_bidi.md'));
        $this->assertIsString($markdown);

        // Mirror GenerateCvContentJob: the AI markdown is overlaid onto the stored document.
        $cv = $this->cv('ar', [
            'generated_markdown' => $markdown."\n\n- طورت واجهات API",
            'email' => 'salem@example.com',
            'education_input' => '',
        ]);
        $cv->update(['document' => $cv->cvDocument()->overlayGeneratedMarkdown($cv->generated_markdown, 'ar')->toArray()]);
        $cv = $cv->fresh();

        $response = app(CvTemplateRenderer::class)->downloadResponse($cv, $template->slug);

        $binary = (string) $response->getContent();
        $dumpDir = storage_path('app/testing');
        if (! is_dir($dumpDir) && ! mkdir($dumpDir, 0755, true) && ! is_dir($dumpDir)) {
            $this->fail('Unable to write Arabic PDF fixture for inspection.');
        }
        file_put_contents($dumpDir.'/arabic-cv-bidi.pdf', $binary);

        $html = app(CvTemplateRenderer::class)->renderHtml($cv, $template->slug);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('text-align: right', $html);

        $extracted = (new PdfParser)->parseContent($binary)->getText();
        $logical = ArabicPdfText::normalizeExtracted($extracted);

        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $extracted);
        $this->assertStringContainsString('API', $extracted);
        $this->assertStringContainsString('salem@example.com', $extracted);
        $this->assertStringNotContainsString('moc.elpmaxe@melas', $extracted);
        $this->assertStringNotContainsString('IPA', $extracted);

        $this->assertStringContainsString('التعليم', $logical);
        $this->assertStringContainsString('جامعة الملك سعود', $logical);
        $this->assertStringContainsString('طورت', $logical);
        $this->assertStringContainsString('واجهات', $logical);
        $this->assertStringContainsString('API', $logical);
        $this->assertStringContainsString('salem@example.com', $logical);
    }

    public function test_mixed_arabic_fields_export_logically_with_symbols_and_lam_alef(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $phrases = [
            'full_name' => 'بلال آل سالم',
            'target_job_title' => 'مهندس أنظمة C++ / C#',
            'summary_input' => 'تطوير الأنظمة لإدارة الآلات باستخدام C++ و PostgreSQL و C#.',
            'experience_input' => 'تطوير تطبيقات Node.js وإدارة CI/CD عبر TLS-1.3.',
            'education_input' => 'بكالوريوس علوم الحاسب من جامعة الآفاق',
            'skills_input' => 'C++, C#, Node.js, CI/CD, TLS-1.3',
        ];
        $cv = $this->cv('ar', [...$phrases, 'generated_markdown' => '']);
        $response = app(CvTemplateRenderer::class)->downloadResponse($cv, $template->slug);
        $binary = $response->getContent();
        $raw = (new PdfParser)->parseContent($binary)->getText();
        $text = ArabicPdfText::normalizeExtracted($raw);
        foreach (['full_name', 'target_job_title', 'summary_input', 'experience_input', 'education_input'] as $field) {
            $this->assertStringContainsString($phrases[$field], $text);
        }
        $this->assertSame($text, ArabicPdfText::normalizeExtracted($text));
        // Reusable visual acceptance fixture, like arabic-cv-bidi.pdf above.
        $directory = storage_path('app/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        file_put_contents($directory.'/arabic-pdf-logical.pdf', $binary);
    }

    public function test_sentence_punctuation_is_painted_at_the_rtl_line_end_after_latin_terms(): void
    {
        $seed = 461018;
        $random = new Randomizer(new Mt19937($seed));
        $letters = str_split('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ');
        $sentences = [];
        $cases = [];
        foreach (['.', '-', '/', '!', '?', ',', ';', ':', '،', '؟', '؛'] as $terminal) {
            foreach (['', 'https://'] as $scheme) {
                foreach (['', '++', '#'] as $suffix) {
                    $root = '';
                    for ($i = 0, $length = $random->getInt(3, 9); $i < $length; $i++) {
                        $root .= $letters[$random->getInt(0, count($letters) - 1)];
                    }
                    $term = $scheme.$root.($scheme === '' ? '' : '.test/path').'.v'.$random->getInt(1, 99).'/rc-2'.$suffix;
                    $sentence = 'خبرة في تطوير الأنظمة باستخدام '.$term.$terminal;
                    $sentences[] = '- '.$sentence;
                    $cases[] = [$term, $terminal, $sentence];
                }
            }
        }
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('ar', [
            'generated_markdown' => '', 'summary_input' => implode("\n", $sentences),
            'experience_input' => '', 'education_input' => '', 'skills_input' => '',
        ]);
        $response = app(CvTemplateRenderer::class)->downloadResponse($cv, $template->slug);
        $pdf = (new PdfParser)->parseContent($response->getContent());
        $logical = ArabicPdfText::normalizeExtracted($pdf->getText());
        $painted = [];
        // Read the actual glyph-showing commands, independently of ActualText:
        // correct logical replacement text cannot mask incorrect visual bidi.
        foreach ($pdf->getPages() as $page) {
            foreach ($page->extractDecodedRawData() as $command) {
                if ($command['o'] === 'Tj') {
                    $painted[] = $command['c'];
                } elseif ($command['o'] === 'TJ') {
                    $painted[] = implode('', array_map(
                        fn ($part) => in_array($part['t'], ['(', '<'], true) ? $part['c'] : '',
                        $command['c'],
                    ));
                }
            }
        }
        foreach ($cases as [$term, $terminal, $sentence]) {
            $context = 'seed='.$seed.', term='.$term.', punctuation='.$terminal;
            $this->assertStringContainsString($sentence, $logical, $context);
            $matches = array_values(array_filter($painted, fn ($glyphs) => str_contains($glyphs, $term)));
            $this->assertCount(1, $matches, $context);
            $glyphs = str_replace(["\u{200E}", "\u{200F}"], '', $matches[0]);
            // PDF glyphs advance left to right. A trailing '/' belongs inside an
            // LTR URL span (B31); every other sentence mark occupies the RTL left
            // end, followed by the intact Latin term.
            $expectedVisualPrefix = ($terminal === '/' && str_starts_with($term, 'https://'))
                ? $term.$terminal
                : $terminal.$term;
            $this->assertStringStartsWith($expectedVisualPrefix, trim($glyphs), $context);
        }
    }

    public function test_download_response_is_non_empty_for_both_templates_and_languages(): void
    {
        $classic = $this->template('classic', 'classic_rtl');
        $renderer = app(CvTemplateRenderer::class);

        foreach ([$classic] as $template) {
            foreach (['ar', 'en'] as $language) {
                $response = $renderer->downloadResponse($this->cv($language), $template->slug);

                $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
                $this->assertGreaterThan(1000, strlen((string) $response->getContent()));
                $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
            }
        }
    }

    public function test_signed_pdf_download_route_accepts_valid_signature_with_template_parameter(): void
    {
        $template = $this->template('classic', 'classic_rtl');
        $cv = $this->cv('en');

        $signedUrl = URL::temporarySignedRoute(
            'api.generated-cvs.pdf',
            now()->addMinutes(30),
            ['generatedCv' => $cv->id]
        );

        $urlWithTemplate = $signedUrl.'&template='.$template->slug;

        $response = $this->get($urlWithTemplate);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
    }

    public function test_seeded_templates_render_the_single_ats_classic_layout(): void
    {
        $this->seed(CvTemplateSeeder::class);
        $renderer = app(CvTemplateRenderer::class);
        $cv = $this->cv('en');

        $this->assertSame(['ats-classic-professional'], CvTemplate::query()->pluck('slug')->all());

        $html = $renderer->renderHtml($cv, 'ats-classic-professional');
        $this->assertStringContainsString('<h1 class="name">Ahmed Ali</h1>', $html);
        $this->assertStringContainsString('<h2 class="section-title">Core Competencies</h2>', $html);

        // Retired template slugs stored on older CVs fall back to the same layout.
        $this->assertSame($html, $renderer->renderHtml($cv, 'executive-leadership-brief'));
    }

    public function test_english_render_has_no_arabic_outside_candidate_typed_fields(): void
    {
        $template = $this->template('classic-en-export', 'classic_rtl');

        $languageLevels = [
            'اللغة الأم (Native)' => 'Native',
            'طليق (C2 / Fluent)' => 'Fluent',
            'مهني متقدم (C1)' => 'Advanced professional (C1)',
            'متوسط (B2)' => 'Intermediate (B2)',
            'أساسي (A2)' => 'Elementary (A2)',
        ];
        $skillNameAr = 'إدارة المشاريع';
        $candidateArabic = [
            'سارة القحطاني',
            'مطورة برمجيات',
            'ملخص مهني مكتوب بالعربية',
            $skillNameAr,
        ];

        $languages = [];
        $i = 0;
        foreach ($languageLevels as $ar => $en) {
            $languages[] = [
                'name' => ['ar' => '', 'en' => 'Spoken-'.$i],
                // Empty `en` — hydrate must backfill from the known key.
                'level' => ['ar' => $ar, 'en' => ''],
            ];
            $i++;
        }

        $cv = $this->cv('en', [
            'full_name' => 'Sara Al-Qahtani',
            'target_job_title' => 'Software Developer',
            'generated_markdown' => '',
            'skills_input' => '',
            'experience_input' => '',
            'education_input' => '',
            'document' => [
                'schema_version' => 1,
                'export_language' => 'en',
                'personal' => [
                    'full_name' => ['ar' => 'سارة القحطاني', 'en' => 'Sara Al-Qahtani'],
                    'headline' => ['ar' => 'مطورة برمجيات', 'en' => 'Software Developer'],
                    'email' => 'sara@example.com',
                    'phone' => '+966500000000',
                    'linkedin' => 'linkedin.com/in/sara',
                    'location' => ['ar' => 'الرياض', 'en' => 'Riyadh'],
                ],
                'summary' => [
                    'ar' => 'ملخص مهني مكتوب بالعربية',
                    'en' => 'A professional summary written in English.',
                ],
                'skills' => [
                    ['name' => ['ar' => $skillNameAr, 'en' => '']],
                    ['name' => ['ar' => '', 'en' => 'Flutter']],
                ],
                'languages' => $languages,
            ],
        ]);

        $html = app(CvTemplateRenderer::class)->renderHtml($cv, $template->slug);

        foreach ($languageLevels as $ar => $en) {
            $this->assertStringContainsString($en, $html);
            $this->assertStringNotContainsString($ar, $html);
        }

        $remainder = $html;
        foreach ($candidateArabic as $typed) {
            $remainder = str_replace($typed, '', $remainder);
        }

        $this->assertDoesNotMatchRegularExpression(
            '/\p{Arabic}/u',
            $remainder,
            'English HTML leaked Arabic outside candidate-typed fields: '.$remainder,
        );
    }

    public function test_template_renders_directly_from_cv_document_payload(): void
    {
        $template = $this->template('classic-doc', 'classic_rtl');
        $cv = $this->cv('en', [
            'full_name' => 'Legacy Name',
            'target_job_title' => 'Legacy Title',
            'email' => 'legacy@example.com',
            'document' => [
                'schema_version' => 1,
                'export_language' => 'en',
                'personal' => [
                    'full_name' => ['ar' => 'اسم وثيقة', 'en' => 'Document Typed Name'],
                    'headline' => ['ar' => 'عنوان وثيقة', 'en' => 'Document Typed Headline'],
                    'email' => 'typed@example.com',
                    'phone' => '+966511111111',
                    'linkedin' => 'linkedin.com/in/typed',
                    'location' => ['ar' => 'جدة', 'en' => 'Jeddah'],
                ],
                'summary' => ['ar' => 'ملخص', 'en' => 'Typed document summary content.'],
                'experience' => [
                    [
                        'company' => ['ar' => 'شركة', 'en' => 'Acme Corp'],
                        'title' => ['ar' => 'مهندس', 'en' => 'Principal Architect'],
                        'narrative' => ['ar' => 'تفاصيل', 'en' => 'Spearheaded cloud migration.'],
                    ],
                ],
            ],
            'generated_markdown' => '',
        ]);

        $html = app(CvTemplateRenderer::class)->renderHtml($cv, $template->slug);

        $this->assertStringContainsString('Document Typed Name', $html);
        $this->assertStringContainsString('Document Typed Headline', $html);
        $this->assertStringContainsString('typed@example.com', $html);
        $this->assertStringContainsString('+966511111111', $html);
        $this->assertStringContainsString('Jeddah', $html);
        $this->assertStringContainsString('Typed document summary content.', $html);
        $this->assertStringContainsString('Principal Architect', $html);
        $this->assertStringNotContainsString('Legacy Name', $html);
        $this->assertStringNotContainsString('legacy@example.com', $html);
    }

    private function template(string $slug, string $rendererKey): CvTemplate
    {
        return CvTemplate::create([
            'name_ar' => $slug,
            'name_en' => ucfirst($slug),
            'slug' => $slug,
            'renderer_key' => $rendererKey,
            'language_direction' => 'both',
            'supported_languages' => ['ar', 'en'],
            'is_active' => true,
            'is_default' => $slug === 'classic',
        ]);
    }

    public function test_exported_pdf_omits_internal_ats_score_and_grade(): void
    {
        $this->seed(CvTemplateSeeder::class);
        $renderer = app(CvTemplateRenderer::class);

        $testCases = [
            ['ats-classic-professional', '94', 'A+'],
            ['ats-classic-professional', '88', 'B+'],
            ['ats-classic-professional', '76', 'C-'],
        ];

        $user = User::factory()->create(['is_premium' => true]);

        foreach ($testCases as [$templateSlug, $score, $grade]) {
            $cv = $this->cv('ar', [
                'user_id' => $user->id,
                'score_total' => (int) $score,
                'grade' => $grade,
            ]);

            $previewHtml = $renderer->renderHtml($cv, $templateSlug);
            $this->assertStringContainsString((string) $score, $previewHtml, "Preview may still show the internal score for {$templateSlug}.");

            $response = $renderer->downloadResponse($cv, $templateSlug, $user);
            $pdfContent = (string) $response->getContent();
            $extracted = (new PdfParser)->parseContent($pdfContent)->getText();

            $this->assertStringNotContainsString("{$score}%", $extracted, "Export must not print ATS score on {$templateSlug}.");
            $this->assertStringNotContainsString('ATS score', $extracted);
            $this->assertStringNotContainsString('نتيجة ATS', $extracted);
        }
    }

    /** @param array<string, mixed> $overrides */
    private function cv(string $language, array $overrides = []): GeneratedCv
    {
        $arabic = $language === 'ar';

        return GeneratedCv::create(array_merge([
            'full_name' => $arabic ? 'أحمد علي' : 'Ahmed Ali',
            'email' => 'candidate@example.com',
            'phone' => '+966500000000',
            'linkedin' => 'linkedin.com/in/candidate',
            'location' => $arabic ? 'الرياض' : 'Riyadh',
            'target_job_title' => $arabic ? 'مطور برمجيات' : 'Software Developer',
            'language' => $language,
            'skills_input' => 'PHP, Laravel',
            'experience_input' => 'Built APIs and improved automated test coverage for internal products.',
            'education_input' => 'BSc Computer Science',
            'generated_markdown' => $arabic
                ? "## الخبرة\n\n- طورت واجهات API\n- حسنت الاختبارات"
                : "## Experience\n\n- Built APIs\n- Improved tests",
            'form_payload' => ['language' => $language],
            'ai_status' => 'completed',
            'score_total' => 88,
            'grade' => 'A',
        ], $overrides));
    }
}
