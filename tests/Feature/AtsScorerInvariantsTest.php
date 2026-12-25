<?php

namespace Tests\Feature;

use App\Cv\CvDocument;
use App\Cv\LegacySectionParser;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use Database\Seeders\JobTitleSeeder;
use App\Models\JobTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Behaviour classes behind the 2026-12-25 ATS review: wording that must not move a score,
 * and text representations that must score alike.
 */
class AtsScorerInvariantsTest extends TestCase
{
    use RefreshDatabase;

    private AtsScoringService $scorer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scorer = new AtsScoringService;
    }

    private function finds(string $text, string $keyword): bool
    {
        return (new ReflectionMethod($this->scorer, 'matchKeyword'))->invoke(
            $this->scorer,
            $text,
            mb_strtolower($text),
            AtsScoringService::normalizeArabic($text),
            $keyword,
        );
    }

    private function quantified(string $text): int
    {
        return (new ReflectionMethod($this->scorer, 'countQuantifiedAchievements'))->invoke($this->scorer, $text);
    }

    // ── Section headings ────────────────────────────────────────────────────────

    #[DataProvider('contentLineProvider')]
    public function test_content_lines_that_contain_a_section_word_never_open_a_section(string $line): void
    {
        foreach (['', '### ', '**'] as $wrap) {
            $wrapped = $wrap.$line.($wrap === '**' ? '**' : '');
            $sections = $this->scorer->extractSections("Experience\n{$wrapped}\nAcme Corp\nBuilt services for clients.");

            $this->assertSame(['experience'], array_keys($sections), $wrapped);
            $this->assertContains($wrapped, $sections['experience']['lines']);
        }
    }

    public static function contentLineProvider(): array
    {
        $lines = [
            'Technical Lead', 'Technical Support Engineer', 'University Lecturer', 'Tools Engineer', 'Skills Coach',
            'Education Officer', 'Career Advisor', 'Customer Profile Analyst', 'King Saud University',
            'Employment Services Officer', '5 years of sales experience', 'Experienced Nurse', 'Licensed Pharmacist',
            'مهندس أدوات', 'مشرف تعليم', 'جامعة الملك سعود', 'منسق ورش عمل', 'مدرب مهارات', 'أخصائي تعليم',
        ];

        return array_combine($lines, array_map(static fn (string $l): array => [$l], $lines));
    }

    #[DataProvider('headingProvider')]
    public function test_real_headings_open_their_section_in_any_decoration(string $section, string $heading): void
    {
        foreach ([$heading, $heading.':', '## '.$heading, '**'.$heading.'**', mb_strtoupper($heading)] as $line) {
            $sections = $this->scorer->extractSections("Jane Doe\n{$line}\nSome body text here");

            $this->assertSame([$section], array_keys($sections), $line);
        }
    }

    public static function headingProvider(): array
    {
        $cases = [];
        foreach ([
            'experience' => ['Experience', 'Work Experience', 'Professional Experience', 'Employment History', 'Work History', 'Career History', 'Relevant Experience', 'الخبرات', 'الخبرة', 'الخبرة العملية', 'الخبرات المهنية', 'خبراتي العملية', 'المسيرة المهنية', 'التاريخ الوظيفي'],
            'education' => ['Education', 'Academic Education', 'Education and Training', 'Education & Certifications', 'التعليم', 'المؤهلات العلمية', 'المؤهلات الأكاديمية', 'التعليم والتدريب'],
            'skills' => ['Skills', 'Technical Skills', 'Core Competencies', 'Areas of Expertise', 'Tools and Technologies', 'Skills & Tools', 'المهارات', 'المهارات التقنية', 'الكفاءات الأساسية', 'مهاراتي', 'المهارات والقدرات'],
            'summary' => ['Summary', 'Professional Summary', 'Profile', 'Career Objective', 'About Me', 'الملخص المهني', 'نبذة عني', 'الهدف الوظيفي', 'نبذة مهنية'],
            'certifications' => ['Certifications', 'Certifications & Licenses', 'Licenses and Certifications', 'Honors and Awards', 'الشهادات', 'الشهادات والدورات', 'الدورات التدريبية', 'الشهادات المهنية'],
        ] as $section => $headings) {
            foreach ($headings as $heading) {
                $cases["{$section}: {$heading}"] = [$section, $heading];
            }
        }

        return $cases;
    }

    public function test_score_does_not_depend_on_which_role_title_is_written_under_experience(): void
    {
        $cv = "Sara Ali\nsara@example.com | +966591890300 | linkedin.com/in/sara\n\nSummary\nSoftware engineer with seven years building backend platforms for banks and retailers, focused on reliable services and clear documentation for teams.\n\nExperience\n%s\nAcme Corp\n2019 - 2024\n- Developed Laravel APIs used by 25 internal users across operations and support.\n- Improved reporting speed by 35%% by optimizing SQL queries and dashboard endpoints.\n- Built Python integrations that reduced manual data entry by 20%%.\n- Managed release planning with agile and scrum workflows and Git version control.\n\nEducation\nBachelor of Computer Science, 2018\n\nSkills\nPHP, Laravel, API, SQL, Git, Agile, Scrum, Backend, JavaScript\n";

        $totals = [];
        foreach (['Platform Owner', 'Technical Lead', 'Technical Support Engineer', 'University Lecturer', 'Skills Coach', 'Career Advisor'] as $role) {
            $totals[$role] = $this->scorer->score(sprintf($cv, $role), 'Solutions Consultant', 'software')['total'];
        }

        $this->assertCount(1, array_unique($totals), json_encode($totals));
    }

    // ── Arabic keywords ─────────────────────────────────────────────────────────

    public function test_every_category_keyword_with_an_arabic_wording_belongs_to_that_category(): void
    {
        $terms = require resource_path('ats/category_terms_ar.php');
        $keywords = AtsScoringService::jobKeywords();

        $this->assertEqualsCanonicalizing(array_diff(array_keys($keywords), ['general']), array_keys($terms));
        foreach ($terms as $category => $entries) {
            $this->assertSame([], array_diff(array_keys($entries), $keywords[$category]), $category);
            $this->assertSame([], array_diff($keywords[$category], array_keys($entries)), $category);
        }
    }

    public function test_arabic_cv_is_credited_for_arabic_wording_in_every_category(): void
    {
        $terms = require resource_path('ats/category_terms_ar.php');

        foreach ($terms as $category => $entries) {
            $labels = array_map(static fn (array $forms): string => $forms[0], array_values($entries));
            $cv = "الملخص المهني\nمختص لديه خبرة واسعة في ".implode('، ', $labels).'.';
            $result = $this->scorer->score($cv, 'مختص', $category);

            $this->assertEqualsCanonicalizing($labels, $result['keywords_found'], $category);
            $this->assertSame([], $result['keywords_missing'], $category);

            $empty = $this->scorer->score("الملخص المهني\nشخص مجتهد يحب القراءة والمشي كل صباح.", 'مختص', $category);
            $this->assertSame([], $empty['keywords_found'], $category);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', implode(' ', $empty['keywords_missing']), $category);
        }
    }

    public function test_english_cv_keyword_results_stay_english(): void
    {
        foreach (AtsScoringService::jobKeywords() as $category => $keywords) {
            $latin = array_values(array_filter($keywords, static fn (string $k): bool => ! preg_match('/\p{Arabic}/u', $k)));
            $result = $this->scorer->score('Summary'."\nProfessional experienced in ".implode(', ', $latin).'.', 'Specialist', $category);

            $this->assertEqualsCanonicalizing($latin, $result['keywords_found'], $category);
        }
    }

    // ── Word boundaries ─────────────────────────────────────────────────────────

    public function test_punctuation_next_to_a_keyword_never_hides_it(): void
    {
        $words = ['إدارة', 'محاسبة', 'جودة', 'تدقيق', 'أتمتة', 'laravel', 'c++', 'c#', 'qa/qc'];

        foreach ($words as $word) {
            $forms = preg_match('/\p{Arabic}/u', $word) ? [$word, 'ال'.$word, 'وال'.$word, 'ب'.$word] : [$word];
            foreach ($forms as $form) {
                foreach (['%s', '%s.', '%s,', '%s،', '(%s)', '%s؛', '"%s"', '%s/أخرى', '%s!', "•%s\n"] as $frame) {
                    $text = 'خبرة في '.sprintf($frame, $form).' منذ سنوات';
                    $this->assertTrue($this->finds($text, $word), $text);
                    $this->assertTrue($this->finds($text, AtsScoringService::normalizeArabic($word)), $text);
                }
            }
        }
    }

    public function test_keywords_never_match_inside_a_longer_word(): void
    {
        foreach ([
            ['تدقيق', 'التدقيقات'], ['شحن', 'مشحونة'], ['بيع', 'طبيعة'], ['cart', 'cartography'], ['git', 'digital'], ['c++', 'c'], ['node', 'nodes'],
        ] as [$keyword, $text]) {
            $this->assertFalse($this->finds("كلمة {$text} هنا", $keyword), "{$keyword} in {$text}");
        }
    }

    // ── Digits ──────────────────────────────────────────────────────────────────

    public function test_arabic_indic_digits_score_exactly_like_western_digits(): void
    {
        $western = "سالم أحمد\nمحاسب أول\nsalem@example.com | +966591890300\n\nالملخص المهني\nمحاسب بخبرة خمس سنوات في المحاسبة وإعداد الميزانية والتحليل المالي والتدقيق للشركات.\n\nالخبرة المهنية\nمحاسب أول | شركة النور | 2020 – 2024\n- أعددت الميزانية السنوية وخفضت التكاليف بنسبة 12.5% خلال عام واحد.\n- نفذت التدقيق الداخلي على 40 حالة.\n- أدرت محفظة بقيمة 1,500,000 ريال.\n\nالتعليم\nبكالوريوس محاسبة | جامعة الملك سعود | 2019\n";
        $indic = strtr($western, array_combine(
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '%'],
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '٪'],
        ));

        $expected = $this->scorer->score($western, 'محاسب أول');
        $this->assertSame($expected['criteria'], $this->scorer->score($indic, 'محاسب أول')['criteria']);
        $this->assertSame(1, $this->scorer->score($indic, 'محاسب')['criteria']['contact']['score'] - 2, 'phone must be seen');
    }

    // ── Quantified achievements ─────────────────────────────────────────────────

    public function test_ratings_in_skills_language_and_education_sections_are_not_achievements(): void
    {
        foreach (['Skills', 'Technical Skills', 'Languages', 'Education', 'المهارات', 'اللغات', 'التعليم'] as $heading) {
            foreach (['', '- ', '• '] as $marker) {
                $rows = array_map(fn (string $r): string => $marker.$r, ['Excel 90%', 'English 75%', 'Teamwork: 95 %', 'إدارة المشاريع 80%', 'المعدل 95٪']);
                $this->assertSame(0, $this->quantified($heading."\n".implode("\n", $rows)), $marker.$heading);
            }
        }
    }

    public function test_achievements_still_count_after_a_ratings_section_ends(): void
    {
        $bullets = "- Reduced cost by 20%\n- Served 150 clients monthly";
        foreach (['Experience', '## Projects', 'Projects', 'Key Achievements', 'الخبرات', 'المشاريع', 'الإنجازات', '## Anything Else'] as $next) {
            $this->assertSame(2, $this->quantified("Skills\nExcel 90%\n\n{$next}\n{$bullets}"), $next);
        }
        $this->assertSame(2, $this->quantified($bullets), 'text without headings');
    }

    // ── Category inference ──────────────────────────────────────────────────────

    public function test_seeded_finance_titles_are_not_scored_as_data_roles(): void
    {
        $this->seed(JobTitleSeeder::class);

        foreach (JobTitle::query()->where('category', 'finance')->get() as $title) {
            foreach ([$title->name_en, $title->name_ar, 'Senior '.$title->name_en] as $name) {
                $this->assertNotSame('data', AtsScoringService::inferCategory($name), $name);
            }
        }
        foreach (['Financial Analyst', 'محلل مالي', 'Credit Analyst', 'محلل ائتمان', 'Investment Analyst', 'محلل استثمار'] as $name) {
            $this->assertSame('finance', AtsScoringService::inferCategory($name), $name);
        }
    }

    public function test_marketing_needs_a_marketing_word(): void
    {
        foreach (['Social Worker', 'Supermarket Cashier', 'Hypermarket Supervisor', 'Social Insurance Officer'] as $title) {
            $this->assertNotSame('marketing', AtsScoringService::inferCategory($title), $title);
        }
        foreach (['Marketing Manager', 'Telemarketing Agent', 'Social Media Specialist', 'Brand Manager', 'Content Creator', 'SEO Specialist'] as $title) {
            $this->assertSame('marketing', AtsScoringService::inferCategory($title), $title);
        }
    }

    // ── Document text used by Job Match ─────────────────────────────────────────

    private function document(string $language): CvDocument
    {
        $t = static fn (string $en, string $ar): array => ['en' => $en, 'ar' => $ar];

        return CvDocument::fromArray([
            'export_language' => $language,
            'personal' => ['full_name' => $t('Sara Ali', 'سارة علي'), 'headline' => $t('Backend Developer', 'مطورة برمجيات'), 'email' => 's@example.com', 'phone' => '+966591890300', 'linkedin' => 'linkedin.com/in/s', 'location' => $t('Riyadh', 'الرياض')],
            'summary' => $t('Backend developer building Laravel platforms for banks and retailers with a focus on reliable services and clear documentation.', 'مطورة برمجيات تبني منصات لارافيل للبنوك وشركات التجزئة مع التركيز على موثوقية الخدمات ووضوح التوثيق وجودة العمل.'),
            'experience' => [
                ['title' => $t('Technical Lead', 'قائد تقني'), 'company' => $t('Acme', 'أكمي'), 'location' => $t('Riyadh', 'الرياض'), 'start_date' => '2021-03', 'is_current' => true, 'bullets' => [$t('Reduced latency by 35%', 'خفضت زمن الاستجابة بنسبة 35%'), $t('Built Laravel APIs for 25 clients', 'طورت واجهات برمجية لعدد 25 عميل')]],
                ['title' => $t('Developer', 'مطورة'), 'company' => $t('Beta', 'بيتا'), 'start_date' => '2018-01', 'end_date' => '2021-02', 'bullets' => [$t('Improved SQL reports by 20%', 'حسنت التقارير بنسبة 20%')]],
            ],
            'education' => [['degree' => $t('BSc Computing', 'بكالوريوس حاسب'), 'institution' => $t('KSU', 'جامعة الملك سعود'), 'start_date' => '2013', 'end_date' => '2017']],
            'skills' => [['name' => $t('Laravel', 'لارافيل')], ['name' => $t('SQL and API design', 'قواعد البيانات')]],
            'certifications' => [['name' => $t('Cloud Practitioner', 'ممارس سحابي'), 'issuer' => $t('AWS', 'أمازون'), 'date' => '2022']],
            'custom_sections' => [['key' => 'dev', 'title' => $t('Professional Development', 'التطوير المهني'), 'body' => $t('Kubernetes workshop', 'ورشة كوبرنيتس')]],
        ]);
    }

    #[DataProvider('languageProvider')]
    public function test_document_text_keeps_dates_bullets_and_custom_sections(string $language): void
    {
        $document = $this->document($language);
        $resolved = $document->resolve();
        $markdown = $resolved->toMarkdown();

        foreach ($resolved->toStructuredSections() as $section) {
            foreach ($section['entries'] ?? [] as $entry) {
                foreach (['title', 'subtitle', 'location', 'date_range', 'description'] as $field) {
                    if (($entry[$field] ?? '') !== '') {
                        $this->assertStringContainsString($entry[$field], $markdown);
                    }
                }
                foreach ($entry['bullets'] ?? [] as $bullet) {
                    $this->assertStringContainsString("\n- {$bullet}", $markdown);
                }
            }
            if (str_starts_with($section['id'], 'custom_')) {
                $this->assertStringContainsString("## {$section['title']}\n\n{$section['content']}", $markdown);
            }
        }
    }

    #[DataProvider('languageProvider')]
    public function test_document_text_parses_back_into_the_same_jobs(string $language): void
    {
        $document = $this->document($language);
        $parsed = LegacySectionParser::experience($document->resolve()->experience, $language);

        $this->assertCount(count($document->experience), $parsed);
        foreach ($document->experience as $i => $job) {
            $this->assertSame($job->title->resolve($language), $parsed[$i]->title->resolve($language));
            $this->assertSame($job->company->resolve($language), $parsed[$i]->company->resolve($language));
            $this->assertSame($job->isCurrent, $parsed[$i]->isCurrent);
            $this->assertNotNull($parsed[$i]->startDate);
            $this->assertCount(count($job->bullets), $parsed[$i]->bullets);
        }
        $this->assertCount(1, LegacySectionParser::education($document->resolve()->education, $language));
    }

    #[DataProvider('languageProvider')]
    public function test_a_document_scores_like_the_markdown_it_was_built_from(string $language): void
    {
        $en = $language === 'en';
        $markdown = $en
            ? "## Professional Summary\nBackend developer with seven years building platforms for banks and retailers, focused on reliable services and clear documentation for teams.\n\n## Core Competencies\nTechnical | PHP, Laravel, SQL, Git, Agile\n\n## Professional Experience\nTechnical Lead | Acme Corp | Riyadh | 2019 – 2024\n- Developed Laravel APIs used by 25 internal users across support.\n- Improved reporting speed by 35% by optimizing SQL queries.\n- Built Python integrations that reduced manual entry by 20%.\n\n## Education\nBachelor of Computer Science | KSU | 2014 – 2018"
            : "## الملخص المهني\nمحاسب بخبرة سبع سنوات في المحاسبة وإعداد الميزانية والتدقيق للشركات المتوسطة مع التركيز على دقة التقارير ووضوحها لفرق العمل.\n\n## الكفاءات الأساسية\nمالية | المحاسبة، الميزانية، التدقيق\n\n## الخبرة المهنية\nمحاسب أول | شركة النور | الرياض | 2019 – 2024\n- أعددت الميزانية السنوية وخفضت التكاليف بنسبة 12%.\n- نفذت التدقيق الداخلي على 40 حالة.\n- أدرت التدفقات النقدية لعدد 15 عميل.\n\n## التعليم\nبكالوريوس محاسبة | جامعة الملك سعود | 2014 – 2018";
        $title = $en ? 'Backend Developer' : 'محاسب أول';
        $form = ['full_name' => 'Sara Ali', 'target_job_title' => $title, 'email' => 's@example.com', 'phone' => '+966591890300', 'linkedin' => 'linkedin.com/in/s', 'language' => $language, 'experience_input' => 'worked', 'education_input' => 'degree', 'skills_input' => 'x'];
        $document = CvDocument::fromLegacy($form)->overlayGeneratedMarkdown($markdown, $language, $title, $form);

        $fromMarkdown = $this->scorer->scoreInput(ScoreInput::fromMarkdownWithIdentity(bodyMarkdown: $markdown, targetJobTitle: $title, fullName: 'Sara Ali', email: 's@example.com', phone: '+966591890300', linkedin: 'linkedin.com/in/s'));
        $fromDocument = $this->scorer->scoreDocument($document);

        // Formatting pacing may differ slightly (section order, blank lines); content criteria may not.
        foreach (['keywords', 'structure', 'experience', 'education', 'summary', 'contact'] as $key) {
            $this->assertSame($fromMarkdown['criteria'][$key]['score'], $fromDocument['criteria'][$key]['score'], $key);
        }
    }

    public static function languageProvider(): array
    {
        return ['en' => ['en'], 'ar' => ['ar']];
    }
}
