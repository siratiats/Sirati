<?php

namespace Tests\Feature;

use App\Enums\ResumeClassification;
use App\Services\Ats\EnhancementGapsBuilder;
use App\Services\AtsScoringService;
use App\Services\CvTextExtractor;
use App\Services\ResumeClassifier;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Invariant tests for B34-B39 (ATS scorer, enhancement gaps, text extractor, resume classifier).
 */
class P2AtsAndClassifierTest extends TestCase
{
    // ── helpers ──────────────────────────────────────────────────────────────────

    private function invoke(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionMethod($object, $method);

        return $reflection->invoke($object, ...$args);
    }

    private function quantified(string $text): int
    {
        return $this->invoke(new AtsScoringService, 'countQuantifiedAchievements', $text);
    }

    private function gapMetrics(string $text): int
    {
        return $this->invoke(new EnhancementGapsBuilder, 'countQuantifiedMetrics', $text);
    }

    private function criterion(array $result, string $key): int
    {
        return $result['criteria'][$key]['score'];
    }

    // ── B34: a perfect keyword match can reach the 30-point maximum ─────────────

    public function test_b34_perfect_keyword_match_reaches_the_criterion_maximum(): void
    {
        $service = new AtsScoringService;
        $max = AtsScoringService::CRITERIA_META['keywords']['max'];

        foreach (['software', 'marketing', 'pharmacy', 'finance'] as $category) {
            $keywords = AtsScoringService::jobKeywords()[$category];
            $title = 'Specialist';
            $cv = "Jane Doe - {$title}\njane@example.com | +966501112233\n\n"
                ."Summary\nA {$title} covering ".implode(', ', $keywords).".\n\n"
                ."Experience\n- Used ".implode(' and ', array_slice($keywords, 0, 6))." daily for 4 years in Riyadh across many teams.\n"
                .'- Applied '.implode(' and ', array_slice($keywords, 6))." to improve results by 30% across 5 branches.\n"
                .'- Delivered more of '.implode(' ', $keywords)." for a growing company with 20 clients since 2020.\n"
                .str_repeat("- Managed a long routine task list involving customer coordination and planning every week.\n", 8)
                ."\nSkills\n".implode(', ', $keywords)."\n\nEducation\nBachelor of Science 2018\n";

            $result = $service->score($cv, $title, $category);

            // Perfect match = base weight + title + early mention must equal the criterion max.
            $this->assertSame($max, $this->criterion($result, 'keywords'), "category {$category}");
        }
    }

    public function test_b34_keyword_components_sum_to_the_criterion_maximum(): void
    {
        $source = file_get_contents((new \ReflectionClass(AtsScoringService::class))->getFileName());
        // base (21) + title (6) + early mention (3) == 30 without relying on the min(30) clamp.
        $this->assertSame(1, preg_match('/round\((\d+) \* \$concaveRatio\)/', $source, $base));
        $this->assertSame(
            AtsScoringService::CRITERIA_META['keywords']['max'],
            (int) $base[1] + 6 + 3,
        );
    }

    // ── B35: heading detection, sham-experience check, seniority stopwords ──────

    #[DataProvider('roleLineProvider')]
    public function test_b35_role_and_bullet_lines_never_hijack_the_current_section(string $roleLine): void
    {
        $cv = "Jane Doe\n\nExperience\n{$roleLine}\nBuilt and shipped customer facing services for many years.\n\nEducation\nBSc Computer Science 2015\n";

        $sections = (new AtsScoringService)->extractSections($cv);

        $this->assertArrayHasKey('experience', $sections);
        $this->assertArrayNotHasKey('skills', $sections, "'{$roleLine}' must stay Experience content");
        $this->assertContains($roleLine, $sections['experience']['lines']);
    }

    public static function roleLineProvider(): array
    {
        $cases = [];
        foreach (['Technical Lead', 'Tools Engineer', 'Skills Coach', 'Education Officer', 'Summary Writer'] as $role) {
            foreach ([' - ', ' | ', ' – ', ' — '] as $sep) {
                $cases["{$role}{$sep}Acme"] = ["{$role}{$sep}Acme Corp"];
            }
        }
        foreach (['- Built internal tools', '• Technical documentation lead', '* Skills training', '– Education outreach'] as $bullet) {
            $cases[$bullet] = [$bullet];
        }

        return $cases;
    }

    public function test_b35_real_headings_are_still_detected(): void
    {
        $cv = "Jane Doe\n\nSummary\nSeasoned engineer.\n\nWork Experience\nDid things.\n\nSkills\nPHP\n\nEducation\nBSc\n\n**Certifications**\nAWS\n";
        $sections = (new AtsScoringService)->extractSections($cv);

        foreach (['summary', 'experience', 'skills', 'education', 'certifications'] as $name) {
            $this->assertArrayHasKey($name, $sections);
        }
    }

    public function test_b35_short_summary_quoted_inside_a_long_experience_section_is_not_a_sham(): void
    {
        $summaryLine = 'Reliable engineer shipping quality software.';
        $experienceBody = $summaryLine."\n"
            ."Led a team of engineers at Acme building billing services from 2019 to 2023.\n"
            ."Reduced infrastructure cost by 30% through careful capacity planning.\n"
            ."Mentored junior developers and improved the release process significantly.\n";
        $cv = "Jane Doe\n\nSummary\n{$summaryLine}\n\nExperience\n{$experienceBody}\nEducation\nBachelor of Science in Computer Science 2018\n";

        $service = new AtsScoringService;
        [, $sections] = $this->invoke($service, 'structureScore', $cv, mb_strtolower($cv), $service->extractSections($cv));

        $this->assertArrayHasKey('experience', $sections, 'genuine experience must not be discarded');
    }

    public function test_b35_experience_that_merely_copies_the_summary_is_still_a_sham(): void
    {
        $copy = 'Reliable engineer shipping quality software for enterprise clients across the region.';
        $cv = "Jane Doe\n\nSummary\n{$copy}\n\nExperience\n{$copy}\n\nEducation\nBachelor of Science in Computer Science 2018\n";

        $service = new AtsScoringService;
        [, $sections] = $this->invoke($service, 'structureScore', $cv, mb_strtolower($cv), $service->extractSections($cv));

        $this->assertArrayNotHasKey('experience', $sections);
    }

    #[DataProvider('seniorityProvider')]
    public function test_b35_seniority_words_alone_never_award_title_points(string $word): void
    {
        $cv = "{$word} Software Engineer\njane@example.com | +966501112233\n\n"
            ."Experience\n- Built web services in PHP and deployed them to the cloud for several customers.\n"
            ."- Wrote automated tests and code reviews for the whole platform team every sprint.\n"
            .str_repeat("- Worked on application servers and databases for the product team daily.\n", 5);

        $result = (new AtsScoringService)->score($cv, "{$word} Accountant", 'finance');

        $this->assertSame([], $result['keywords_found']);
        $this->assertSame(0, $this->criterion($result, 'keywords'), "'{$word}' must not match a different profession");
    }

    public static function seniorityProvider(): array
    {
        return array_combine(
            ['Senior', 'Junior', 'Lead', 'Principal', 'Chief', 'Head', 'Associate'],
            array_map(fn (string $w) => [$w], ['Senior', 'Junior', 'Lead', 'Principal', 'Chief', 'Head', 'Associate']),
        );
    }

    public function test_b35_profession_word_in_title_still_matches(): void
    {
        $cv = "Senior Accountant\njane@example.com | +966501112233\n\nExperience\n"
            ."- Prepared monthly accounting reports for several subsidiaries during 2021 and 2022.\n"
            ."- Reconciled ledgers and supported the annual audit with detailed working papers.\n"
            ."- Trained two new colleagues on the month end close process and its controls.\n"
            ."- Reviewed supplier invoices and approved payments within the agreed deadlines.\n"
            ."\nEducation\nBachelor of Commerce 2015\n";
        $result = (new AtsScoringService)->score($cv, 'Senior Accountant', 'finance');

        // Title match (+6) and early mention (+3) come from "accountant", not from "senior".
        $this->assertGreaterThanOrEqual(9, $this->criterion($result, 'keywords'));
    }

    // ── B36: keyword / education / metric false positives ────────────────────────

    #[DataProvider('nosqlProvider')]
    public function test_b36_nosql_is_not_sql(string $line): void
    {
        $cv = "Jane Doe\nSkills\n{$line}\nExperience\n- Built dashboards for the analytics team.\n";
        $found = (new AtsScoringService)->score($cv, 'Data Analyst', 'data')['keywords_found'];

        $this->assertNotContains('sql', $found);
    }

    public static function nosqlProvider(): array
    {
        return [['NoSQL MongoDB'], ['nosql, Redis'], ['NOSQL databases'], ['Cassandra (NoSQL)']];
    }

    #[DataProvider('sqlFlavorsProvider')]
    public function test_b36_real_sql_flavors_still_match(string $line): void
    {
        $cv = "Jane Doe\nSkills\n{$line}\nExperience\n- Built dashboards for the analytics team.\n";
        $found = (new AtsScoringService)->score($cv, 'Data Analyst', 'data')['keywords_found'];

        $this->assertContains('sql', $found);
    }

    public static function sqlFlavorsProvider(): array
    {
        return [['MySQL'], ['PostgreSQL'], ['SQL Server'], ['SQLite and SQL']];
    }

    #[DataProvider('noCredentialProvider')]
    public function test_b36_tools_and_job_titles_are_not_credentials(string $line): void
    {
        $cv = "Jane Doe\n\nSkills\n{$line}\n\nExperience\n- Handled routine office work for a busy team for two years.\n";
        $result = (new AtsScoringService)->score($cv, 'Office Assistant', 'administration');

        // Without a degree, certification or year, education must score nothing.
        $this->assertSame(0, $this->criterion($result, 'education'), $line);
    }

    public static function noCredentialProvider(): array
    {
        return [
            ['Microsoft Word, Google Docs'],
            ['Google Sheets, Microsoft Excel, Meta Business Suite'],
            ['Role: Pharmacist'],
            ['Pharmacy assistant, pharmaceutical sales, pharmacology notes'],
            ['Amazon Web Services console, Salesforce admin, HubSpot CRM'],
        ];
    }

    #[DataProvider('realCredentialProvider')]
    public function test_b36_real_credentials_still_score(string $line): void
    {
        $cv = "Jane Doe\n\nEducation\n{$line}\n\nExperience\n- Handled routine work for a busy team for two years.\n";
        $result = (new AtsScoringService)->score($cv, 'Office Assistant', 'administration');

        $this->assertGreaterThanOrEqual(2, $this->criterion($result, 'education'), $line);
    }

    public static function realCredentialProvider(): array
    {
        return [
            ['PharmD, King Saud University'],
            ['B.Pharm, Cairo University'],
            ['Doctor of Pharmacy'],
            ['Bachelor of Pharmacy'],
            ['Google Career Certificate in Project Management'],
            ['AWS Certified Solutions Architect'],
            ['Microsoft Certified: Azure Fundamentals'],
            ['PMP'],
        ];
    }

    #[DataProvider('nonMetricLineProvider')]
    public function test_b36_punctuation_and_date_headers_are_not_metrics(string $line): void
    {
        $this->assertSame(0, $this->quantified($line), $line);
    }

    public static function nonMetricLineProvider(): array
    {
        $cases = [
            ['- Simple line. k'],
            ['Notes about the work, SAR'],
            ['foo, SAR'],
            ['See also .. m and then ... b'],
            ['Pharmacist, ريال'],
        ];
        foreach (['03/2020 - 05/2023', '1/2019 – 12/2021', '2020/03 - 2023/05', '11.2018 - 02.2020'] as $range) {
            $cases["Led range {$range}"] = ["Led the pharmacy team {$range}"];
            $cases["Header {$range}"] = [$range];
        }

        return $cases;
    }

    #[DataProvider('metricLineProvider')]
    public function test_b36_genuine_metrics_are_counted(string $line): void
    {
        $this->assertSame(1, $this->quantified($line), $line);
    }

    public static function metricLineProvider(): array
    {
        return [
            ['Served 2000 patients every month'],
            ['Handled 1999 customers daily'],
            ['Onboarded 2024 clients'],
            ['Grew revenue by 25%'],
            ['Saved 3,500,000 SAR annually'],
            ['Saved $40M in costs'],
            ['Dispensed 150 prescriptions per day as a pharmacist, Led 5 shifts'],
        ];
    }

    public function test_b36_a_bare_year_is_still_not_a_metric(): void
    {
        $this->assertSame(0, $this->quantified('Led the migration project in 2019'));
        $this->assertSame(0, $this->quantified('Managed the warehouse team in 2023'));
    }

    // ── B37: EnhancementGapsBuilder ──────────────────────────────────────────────

    #[DataProvider('gapMetricProvider')]
    public function test_b37_ranges_grouped_numbers_and_counts_are_metrics(string $text): void
    {
        $this->assertGreaterThanOrEqual(1, $this->gapMetrics($text), $text);
    }

    public static function gapMetricProvider(): array
    {
        return [
            ['Supported 100 - 150 users per day'],
            ['Supported 10 – 25 clients'],
            ['Managed a 1 000 000 SAR budget'],
            ['Managed a budget of 2 500 000 USD'],
            ['Served 2000 clients'],
            ['Onboarded 1999 customers'],
        ];
    }

    #[DataProvider('gapNonMetricProvider')]
    public function test_b37_phones_dates_and_ranges_without_units_are_not_metrics(string $text): void
    {
        $this->assertSame(0, $this->gapMetrics($text), $text);
    }

    public static function gapNonMetricProvider(): array
    {
        return [
            ['Phone: +966 50 123 4567'],
            ['Call 0501234567 or 011-123-4567'],
            ['Worked 03/2020 - 05/2023'],
            ['Worked 2019 - 2021'],
            ['Joined in 2020'],
            ['Worked from 2018 - 2020 and 2021 - Present'],
        ];
    }

    public function test_b37_only_real_bullets_are_suggested_as_metric_bullets(): void
    {
        $resume = "Jane Doe\n\n## Experience\nSenior Software Engineer at Acme Corporation Riyadh\nAcme Corporation, Riyadh, Saudi Arabia\n01/2020 - 05/2023\n"
            ."- Built internal tooling for the platform engineering team\n"
            ."* Maintained the deployment pipeline for the mobile applications\n"
            ."- Reduced costs by 30% across all hosting accounts\n\n## Education\nBSc Computer Science 2015\n";

        $bullets = $this->invoke(new EnhancementGapsBuilder, 'extractUnquantifiedExperienceBullets', $resume, 5);

        $this->assertSame([
            'Built internal tooling for the platform engineering team',
            'Maintained the deployment pipeline for the mobile applications',
        ], $bullets);
    }

    #[DataProvider('linkedInProvider')]
    public function test_b37_linkedin_detection_matches_the_scorer(string $text, bool $expected): void
    {
        $builderSees = $this->invoke(new EnhancementGapsBuilder, 'hasLinkedIn', $text);
        $scorerSees = (bool) preg_match('/linkedin\.com\/in\//iu', $text);

        $this->assertSame($expected, $builderSees);
        $this->assertSame($scorerSees, $builderSees, 'gap list and scorer must agree');
    }

    public static function linkedInProvider(): array
    {
        return [
            ['linkedin.com/in/jane-doe', true],
            ['https://www.linkedin.com/in/jane-doe/', true],
            ['linkedin.com/pub/jane-doe/1/2/3', false],
            ['https://linkedin.com/company/acme', false],
            ['no profile here', false],
        ];
    }

    // ── B38: .txt uploads fail closed on unreadable encodings ────────────────────

    private function extractTxt(string $bytes): array
    {
        $file = UploadedFile::fake()->createWithContent('cv.txt', $bytes);
        $request = Request::create('/analyze', 'POST', [], [], ['resume_file' => $file]);

        return (new CvTextExtractor)->extract($request);
    }

    private function windows1256Arabic(int $length): string
    {
        // Deterministic Windows-1256 Arabic letters (0xC7-0xED) with ASCII spaces, never valid UTF-8.
        $bytes = '';
        for ($i = 0; $i < $length; $i++) {
            $bytes .= $i % 6 === 5 ? ' ' : chr(0xC7 + (($i * 7) % 38));
        }

        return $bytes;
    }

    #[DataProvider('windows1256LengthProvider')]
    public function test_b38_windows_1256_txt_is_rejected(int $length): void
    {
        $bytes = $this->windows1256Arabic($length);
        $this->assertFalse(mb_check_encoding($bytes, 'UTF-8'));

        try {
            $this->extractTxt($bytes);
            $this->fail('Unreadable Windows-1256 text was accepted');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('resume_file', $e->errors());
        }
    }

    public static function windows1256LengthProvider(): array
    {
        return [[112], [200], [1000], [5000]];
    }

    public function test_b38_real_windows_1256_encoding_is_rejected_when_iconv_supports_it(): void
    {
        if (! function_exists('iconv')) {
            $this->markTestSkipped('iconv unavailable');
        }
        $utf8 = str_repeat('الخبرة العملية والمؤهلات العلمية والمهارات ', 6);
        $encoded = @iconv('UTF-8', 'Windows-1256', $utf8);
        if ($encoded === false) {
            $this->markTestSkipped('iconv lacks Windows-1256');
        }

        $this->expectException(ValidationException::class);
        $this->extractTxt($encoded);
    }

    public function test_b38_mangled_question_mark_text_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->extractTxt(implode(' ', array_fill(0, 30, '??????')));
    }

    public function test_b38_readable_utf8_text_is_accepted_in_every_supported_framing(): void
    {
        $arabic = str_repeat('الخبرة العملية: مهندس برمجيات في الرياض مع خبرة في تطوير الأنظمة. ', 3);
        $latin = str_repeat('Software engineer in Riyadh with experience building backend systems. ', 3);

        foreach ([$arabic, $latin] as $text) {
            $this->assertSame(trim($text), $this->extractTxt($text)['text']);
            $this->assertSame(trim($text), $this->extractTxt("\xEF\xBB\xBF".$text)['text'], 'UTF-8 BOM');
            $utf16 = "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
            $this->assertSame(trim($text), $this->extractTxt($utf16)['text'], 'UTF-16LE BOM');
        }
    }

    public function test_b38_short_readable_text_keeps_the_too_short_error(): void
    {
        try {
            $this->extractTxt('Too short.');
            $this->fail('expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('resume_text', $e->errors());
        }
    }

    // ── B39: ResumeClassifier ────────────────────────────────────────────────────

    private function arabicCv(string $summary, string $experience, string $education, string $skills): string
    {
        return "محمد العتيبي\nmo@example.com | +966501234567\n\n"
            ."{$summary}\nمهندس برمجيات يبحث عن فرصة جديدة.\n\n"
            ."{$experience}\n2019 - 2023 شركة الرياض للتقنية\n\n"
            ."{$education}\nبكالوريوس علوم الحاسب\n\n"
            ."{$skills}\nلارافيل، فلاتر\n";
    }

    #[DataProvider('arabicHeadingProvider')]
    public function test_b39_arabic_headings_match_regardless_of_teh_marbuta_spelling(string $summary, string $exp, string $edu, string $skills): void
    {
        $classifier = new ResumeClassifier;
        $text = $this->arabicCv($summary, $exp, $edu, $skills);

        $this->assertSame(ResumeClassification::Resume, $classifier->classify($text));
    }

    public static function arabicHeadingProvider(): array
    {
        return [
            'teh marbuta' => ['نبذة عني', 'خبرة', 'جامعة الملك سعود', 'مهارة'],
            'heh spelling' => ['نبذه عني', 'خبره', 'جامعه الملك سعود', 'مهاره'],
            'competence' => ['نبذة عني', 'الخبرة', 'جامعة', 'كفاءة'],
            'competence heh' => ['نبذه مهنيه', 'الخبره', 'جامعه', 'كفاءه'],
            'plural forms' => ['ملخص مهني', 'خبرات', 'المؤهلات', 'مهارات'],
        ];
    }

    public function test_b39_arabic_heading_alone_counts_as_a_core_section(): void
    {
        $classifier = new ResumeClassifier;
        $score = new ReflectionMethod($classifier, 'hasAnyMatch');

        $sections = (new \ReflectionClass($classifier))->getReflectionConstant('CORE_RESUME_SECTIONS')->getValue();
        foreach (['خبرة', 'جامعة', 'مهارة', 'كفاءة', 'خبره', 'جامعه', 'مهاره', 'كفاءه'] as $word) {
            $text = "line one\n{$word}\nline two";
            $this->assertTrue(
                $score->invoke($classifier, $text, AtsScoringService::normalizeArabic($text), $sections),
                $word,
            );
        }
    }

    private function englishCv(string $extraLine): string
    {
        return "Sara Ahmed\nsara@example.com | +966501234567 | linkedin.com/in/sara\n\n"
            ."Summary\nExperienced professional in Riyadh.\n\n"
            ."Experience\n2018 - 2023 Operations Specialist, Acme\n- Led a team and improved delivery times\n- Managed vendors and reduced costs\n{$extraLine}\n\n"
            ."Education\nBachelor degree, King Saud University\n\n"
            ."Skills\nPlanning, Excel, Coordination\n";
    }

    #[DataProvider('incidentalSignalProvider')]
    public function test_b39_incidental_non_resume_vocabulary_does_not_reject_a_real_cv(string $line): void
    {
        $this->assertSame(
            ResumeClassification::Resume,
            (new ResumeClassifier)->classify($this->englishCv($line)),
            $line,
        );
    }

    public static function incidentalSignalProvider(): array
    {
        return [
            ['- Reconciled payments at Al Rajhi Bank'],
            ['- Served corporate clients of البنك الأول'],
            ['National ID: 1012345678'],
            ['Iqama number available on request'],
            ['- Built iOS apps in Swift and Objective-C'],
            ['رخصة قيادة سعودية سارية'],
            ['Certificate of Completion, First Aid 2022'],
            ['- Approved each purchase order for the branch'],
            ['National ID, Iqama, and driving license details on request; worked with Al Rajhi'],
        ];
    }

    public function test_b39_swift_language_is_not_a_banking_signal_but_swift_codes_are(): void
    {
        $classifier = new ResumeClassifier;
        $pattern = null;
        foreach (array_keys((new \ReflectionClass($classifier))->getReflectionConstant('NON_RESUME_PATTERNS')->getValue()) as $candidate) {
            if (str_contains($candidate, 'swift')) {
                $pattern = $candidate;
            }
        }
        $this->assertNotNull($pattern);

        foreach (['Swift', 'I code in Swift and Kotlin', 'swift delivery', 'bic', 'Bic pens'] as $text) {
            $this->assertSame(0, preg_match($pattern, $text), $text);
        }
        foreach (['SWIFT code: RJHISARI', 'SWIFT/BIC RJHISARI', 'BIC code', 'Swift number'] as $text) {
            $this->assertSame(1, preg_match($pattern, $text), $text);
        }
    }

    public function test_b39_genuine_non_resume_documents_are_still_rejected(): void
    {
        $classifier = new ResumeClassifier;

        $invoice = "Tax Invoice\nInvoice number: 1234\nBill to: Acme\nSubtotal 100 SAR\nVAT 15%\nGrand total 115 SAR\nPurchase order PO-55\nPayment terms: net 30\nAl Rajhi Bank\n";
        $transfer = "Bank transfer receipt\nIBAN: SA4420000001234567891234\nSWIFT code RJHISARI\nBeneficiary: Mohammed\nAmount: 5,000 SAR\nTransaction ID 889\n";
        $idDoc = "Saudi Arabia\nNational ID number 1012345678\nIqama number 2012345678\nPassport number A1234567\nلا يوجد أي خبرات هنا\n";

        $this->assertSame(ResumeClassification::NotResume, $classifier->classify($invoice));
        $this->assertSame(ResumeClassification::NotResume, $classifier->classify($transfer));
        $this->assertSame(ResumeClassification::NotResume, $classifier->classify($idDoc));
    }
}
