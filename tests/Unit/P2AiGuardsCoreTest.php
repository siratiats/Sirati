<?php

namespace Tests\Unit;

use App\Services\Ai\AnalysisAdviceResultGuard;
use App\Services\Ai\EnhanceCvFieldResultGuard;
use App\Services\Ai\PostGenerationInvariantChecker;
use App\Support\ArabicIndicDigits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Invariants of the AI grounding guards (B18, B19, B20), stated over classes of
 * input (every blank form, every scale, every digit script, every separator)
 * rather than the strings that exposed them.
 *
 * Production call sites: AnalysisAdviceResultGuard (analysis_advice cache/persist),
 * EnhanceCvFieldResultGuard (enhance-field API) and PostGenerationInvariantChecker
 * (enhance_from_analysis / generate_cv) via App\Services\Ai\CachedCvAiProvider.
 */
class P2AiGuardsCoreTest extends TestCase
{
    private const ARABIC_INDIC = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    private static function indic(string $ascii): string
    {
        return strtr($ascii, array_combine(range('0', '9'), self::ARABIC_INDIC));
    }

    // ------------------------------------------------------------------ B18

    /** @return array<string, array{mixed}> */
    public static function blankValues(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'spaces' => ['   '],
            'whitespace mix' => [" \n\t\r "],
            'non-string int' => [5],
            'non-string array' => [['x']],
        ];
    }

    #[DataProvider('blankValues')]
    public function test_blank_primary_summary_never_hides_the_alias_value(mixed $blank): void
    {
        $out = AnalysisAdviceResultGuard::enforce(['executive_summary' => $blank, 'summary' => 'ملخص حقيقي / Real']);

        $this->assertSame('ملخص حقيقي / Real', $out['executive_summary']);
    }

    /** @return array<string, array{mixed}> */
    public static function blankPriorityLists(): array
    {
        return [
            'null' => [null],
            'empty list' => [[]],
            'blank items' => [['', '   ', " \n"]],
            'non-string items' => [[1, null, ['a']]],
            'not a list' => ['text'],
        ];
    }

    #[DataProvider('blankPriorityLists')]
    public function test_blank_primary_priorities_never_hide_the_alias_list(mixed $blank): void
    {
        $out = AnalysisAdviceResultGuard::enforce(['top_priorities' => $blank, 'recommendations' => ['', 'Add metrics', 'أضف أرقاماً']]);

        $this->assertSame(['', 'Add metrics', 'أضف أرقاماً'], $out['top_priorities']);
    }

    public function test_aliases_are_written_back_under_canonical_keys_and_extras_survive(): void
    {
        $out = AnalysisAdviceResultGuard::enforce(['summary' => 'S', 'bullet_improvements' => [['a' => 1]]]);
        $this->assertSame('S', $out['executive_summary']);
        $this->assertArrayNotHasKey('top_priorities', $out);
        $this->assertSame([['a' => 1]], $out['bullet_improvements']);

        $out = AnalysisAdviceResultGuard::enforce(['recommendations' => ['R']]);
        $this->assertSame(['R'], $out['top_priorities']);
        $this->assertArrayNotHasKey('executive_summary', $out);
    }

    public function test_non_blank_primary_wins_over_alias(): void
    {
        $out = AnalysisAdviceResultGuard::enforce([
            'executive_summary' => 'primary', 'summary' => 'alias',
            'top_priorities' => ['p'], 'recommendations' => ['r'],
        ]);

        $this->assertSame('primary', $out['executive_summary']);
        $this->assertSame(['p'], $out['top_priorities']);
    }

    public function test_either_core_field_alone_is_enough_and_both_blank_is_rejected(): void
    {
        $this->assertSame(['x'], AnalysisAdviceResultGuard::enforce(['executive_summary' => ' ', 'top_priorities' => ['x']])['top_priorities']);

        foreach ([
            ['executive_summary' => '  ', 'summary' => '', 'top_priorities' => [], 'recommendations' => ['  ']],
            ['summary' => null],
            [],
        ] as $payload) {
            try {
                AnalysisAdviceResultGuard::enforce($payload);
                $this->fail('Expected rejection for '.json_encode($payload));
            } catch (UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ ArabicIndicDigits

    public function test_arabic_separators_are_mapped_only_between_digits(): void
    {
        $this->assertSame('50,000 ريال بنسبة 35.5٪', ArabicIndicDigits::normalize('٥٠٬٠٠٠ ريال بنسبة ٣٥٫٥٪'));
        $this->assertSame('1,234,567.89', ArabicIndicDigits::normalize('١٬٢٣٤٬٥٦٧٫٨٩'));
        $this->assertSame('1,234', ArabicIndicDigits::normalize('1٬234'));
        // Not digit-flanked: left alone, so Arabic text punctuation is never rewritten.
        foreach (['٬', '٫', 'نص ٬ نص', '٬٠', '٠٫', 'ب٬ب', '٠ ٬ ٠', '٠٬ ٠'] as $text) {
            $this->assertSame(
                strtr($text, array_combine(self::ARABIC_INDIC, range('0', '9'))),
                ArabicIndicDigits::normalize($text),
                $text,
            );
        }
    }

    public function test_digit_normalization_is_idempotent_and_ascii_is_untouched(): void
    {
        foreach (['٥٠٬٠٠٠٫٥', '1,234.5', 'abc ٣', ''] as $text) {
            $once = ArabicIndicDigits::normalize($text);
            $this->assertSame($once, ArabicIndicDigits::normalize($once));
        }
        $this->assertSame('1234567890', ArabicIndicDigits::normalize('١٢٣٤٥٦٧٨٩٠'));
    }

    // ------------------------------------------------------------------ B19

    /**
     * @param  array<string, mixed>  $result
     * @return list<array{text: string, kind: string}>
     */
    private function claims(string $enhanced, string $draft, string $lang = 'en', string $kind = 'metric'): array
    {
        $out = (new EnhanceCvFieldResultGuard)->enforce(['enhanced_text' => $enhanced], $draft, $lang);

        return array_values(array_filter($out['unverified_claims'], static fn (array $c): bool => $c['kind'] === $kind));
    }

    /** @return array<string, array{string}> */
    public static function years(): array
    {
        $cases = [];
        foreach ([1990, 1999, 2000, 2008, 2019, 2023, 2024, 2029] as $year) {
            $cases[(string) $year] = [(string) $year];
        }

        return $cases;
    }

    #[DataProvider('years')]
    public function test_arabic_indic_years_in_enhanced_text_are_checked_like_latin_years(string $year): void
    {
        $arabic = self::indic($year);

        $this->assertSame([$year], array_column($this->claims("عملت منذ {$arabic}", 'عملت في الرياض', 'ar', 'date'), 'text'));
        $this->assertSame([$year], array_column($this->claims("Worked since {$year}", 'Worked in Riyadh', 'en', 'date'), 'text'));
        // Supported in either script of the draft.
        $this->assertSame([], $this->claims("عملت منذ {$arabic}", "worked {$year}", 'ar', 'date'));
        $this->assertSame([], $this->claims("Worked since {$year}", "عملت {$arabic}", 'en', 'date'));
    }

    public function test_a_year_is_not_supported_by_a_longer_number_containing_it(): void
    {
        $this->assertCount(1, $this->claims('Joined in 2023', 'Budget 120230 SAR', 'en', 'date'));
    }

    /** @return array<string, array{string, string}> number, scale */
    public static function scaleCases(): array
    {
        $cases = [];
        foreach (['5', '12', '250', '1.5'] as $n) {
            foreach (['K', 'M', 'B', 'x'] as $s) {
                $cases["{$n}{$s}"] = [$n, $s];
            }
        }

        return $cases;
    }

    #[DataProvider('scaleCases')]
    public function test_a_scaled_metric_needs_the_same_scale_in_the_draft(string $n, string $scale): void
    {
        $enhanced = "Delivered {$n}{$scale} outcome";

        $this->assertSame(["{$n}{$scale}"], array_column($this->claims($enhanced, "Built {$n} APIs"), 'text'), 'bare number is not the scaled number');
        $this->assertSame(["{$n}{$scale}"], array_column($this->claims($enhanced, "Built {$n} years"), 'text'));
        foreach (['K', 'M', 'B', 'x'] as $other) {
            if ($other !== $scale) {
                $this->assertCount(1, $this->claims($enhanced, "Got {$n}{$other}"), "{$n}{$other} must not support {$n}{$scale}");
            }
        }
        $this->assertSame([], $this->claims($enhanced, "Got {$n}{$scale}"));
        $this->assertSame([], $this->claims($enhanced, 'Got '.$n.' '.strtolower($scale)));
    }

    public function test_an_unscaled_metric_is_not_supported_by_a_scaled_draft_number(): void
    {
        $this->assertCount(1, $this->claims('Led 5 years of work', 'Raised 5M'));
        $this->assertSame([], $this->claims('Led 5 years of work', 'Led 5 years'));
    }

    public function test_scale_words_are_equivalent_across_notations_and_languages(): void
    {
        $this->assertSame([], $this->claims('Raised 5M', 'Raised 5 million'));
        $this->assertSame([], $this->claims('Raised 5 million', 'raised 5M'));
        $this->assertSame([], $this->claims('Raised 5K', 'جمعت 5 ألف', 'en'));
        $this->assertCount(1, $this->claims('جمعت 5 مليون', 'raised 5 ألف', 'ar'));
    }

    /** @return array<string, array{string}> */
    public static function bareLargeNumbers(): array
    {
        return [
            '9 digits' => ['100000000'],
            '10 digits' => ['2500000000'],
            '12 digits' => ['123456789012'],
            '9 nines' => ['999999999'],
        ];
    }

    #[DataProvider('bareLargeNumbers')]
    public function test_an_unformatted_large_count_is_a_metric_not_a_phone(string $digits): void
    {
        $this->assertSame(["{$digits} users"], array_column($this->claims("Reached {$digits} users", 'Built an app'), 'text'));
        $this->assertSame([], $this->claims("Reached {$digits} users", "Reached {$digits} users"));
    }

    /** @return array<string, array{string}> */
    public static function formattedPhones(): array
    {
        return [
            'e164' => ['+966501234567'],
            'spaced +' => ['+966 50 123 4567'],
            'dashed' => ['050-123-4567'],
            'parens' => ['(555) 123-4567'],
            'dots' => ['555.123.4567'],
            'local 0' => ['0501234567'],
            'arabic digits' => [self::indic('+966 50 123 4567')],
        ];
    }

    #[DataProvider('formattedPhones')]
    public function test_formatted_phone_numbers_are_never_metrics(string $phone): void
    {
        $this->assertSame([], $this->claims("Contact {$phone} for 5 years of details", 'Contact me for 5 years of details'));
    }

    /** @return array<string, array{string, string}> */
    public static function percentRanges(): array
    {
        return [
            '20-30' => ['20', '30'],
            '5-10' => ['5', '10'],
            '1.5-2.5' => ['1.5', '2.5'],
            '10-15 en dash' => ['10', '15'],
        ];
    }

    #[DataProvider('percentRanges')]
    public function test_both_bounds_of_a_percent_range_must_be_in_the_draft(string $a, string $b): void
    {
        $enhanced = "Grew {$a}-{$b}%";

        $this->assertSame(["{$a}%", "{$b}%"], array_column($this->claims($enhanced, 'Grew'), 'text'));
        $this->assertSame([], $this->claims($enhanced, "Grew {$a}-{$b}%"));
        $this->assertSame([], $this->claims($enhanced, "Grew {$a}% to {$b}%"));
        $this->assertSame(["{$a}%"], array_column($this->claims($enhanced, "Grew {$b}%"), 'text'), 'invented lower bound');
        $this->assertSame([], $this->claims("Grew {$a}–{$b}%", "Grew {$a}-{$b}%"));
    }

    public function test_an_unit_range_checks_each_bound_and_dates_are_not_mistaken_for_ranges(): void
    {
        $this->assertSame([], $this->claims('Over 5-10 years', 'Over 5-10 years'));
        $this->assertCount(1, $this->claims('Over 5-10 years', 'Over 5 years'));
        // Month-year dates are stripped, ratios/percent ranges are not.
        $this->assertSame([], $this->claims('Since 05-2020 and 5/2021', 'Since 05-2020 and 5/2021', 'en'));
        $this->assertCount(2, $this->claims('Cut 10-12%', 'Cut it'));
    }

    /** @return array<string, array{string}> */
    public static function accusativeForms(): array
    {
        return [
            'alef + fathatan' => ["مستخدماً"],
            'fathatan + alef' => ["مستخدمًا"],
            'bare alef' => ['مستخدما'],
            'plain' => ['مستخدم'],
            'plural' => ['مستخدمين'],
            'with fatha' => ["مستخدمَ"],
        ];
    }

    #[DataProvider('accusativeForms')]
    public function test_arabic_unit_words_are_recognised_in_every_case_ending(string $unit): void
    {
        $this->assertCount(1, $this->claims("خدمة 30 {$unit}", 'خدمة عملاء', 'ar'));
        $this->assertCount(1, $this->claims('خدمة '.self::indic('30')." {$unit}", 'خدمة عملاء', 'ar'));
        $this->assertSame([], $this->claims("خدمة 30 {$unit}", 'خدمة 30 عميل', 'ar'));
    }

    public function test_arabic_numbers_with_separators_are_grounded_against_equal_ascii_draft_numbers(): void
    {
        $this->assertSame([], $this->claims('وفرت ٥٠٬٠٠٠ ريال بنسبة ٣٥٫٥٪', 'saved 50,000 SAR by 35.5%', 'ar'));
        $this->assertCount(2, $this->claims('وفرت ٥٠٬٠٠٠ ريال بنسبة ٣٥٫٥٪', 'saved 50 SAR by 35%', 'ar'));
    }

    public function test_a_year_range_never_swallows_the_count_that_follows_it(): void
    {
        foreach (['2021-2023 999 users', '2019 – 2022 999 users', '2021-23 999 users', '2021 - Present 999 users'] as $text) {
            $this->assertSame(['999 users'], array_column($this->claims($text, 'Backend dev 2019 2020 2021 2022 2023 present'), 'text'), $text);
        }
        $this->assertSame([], $this->claims('2021-2023 999 users', '2021-2023 999 users'));
    }

    public function test_a_counted_year_is_a_metric_but_a_dated_year_is_not(): void
    {
        $this->assertSame(['2020 users'], array_column($this->claims('Served 2020 users', 'Served users'), 'text'));
        $this->assertSame([], $this->claims('Served users since 2020.', 'Served users 2020', 'en'));
    }

    // ------------------------------------------------------------------ B20

    /**
     * @param  list<string>  $keywords
     * @return array{passed: bool, missing_source_metrics: list<string>, missing_gap_answers: list<string>, all_missing: list<string>}
     */
    private function check(string $markdown, string $resume = '', array $gap = []): array
    {
        return (new PostGenerationInvariantChecker)->check($markdown, [
            'enhancement_context' => ['resume_text' => $resume, 'gap_answers' => $gap],
        ]);
    }

    #[DataProvider('scaleCases')]
    public function test_dropping_a_scaled_source_metric_is_detected_even_if_the_bare_number_survives(string $n, string $scale): void
    {
        $source = "{$n} years. {$n}{$scale} budget.";

        $dropped = $this->check("{$n} years.", $source);
        $this->assertFalse($dropped['passed']);
        $this->assertSame(["Source CV metric: {$n}{$scale}"], $dropped['missing_source_metrics']);

        $this->assertTrue($this->check("{$n} years and {$n}{$scale} budget.", $source)['passed']);
        $this->assertTrue($this->check("{$n} years and {$n} ".strtolower($scale).' budget.', $source)['passed']);
    }

    public function test_a_scaled_marker_does_not_satisfy_an_unscaled_source_count(): void
    {
        $result = $this->check('Raised 5M.', 'Led 5 years of delivery.');

        $this->assertFalse($result['passed']);
        $this->assertSame(['Source CV metric: 5 years'], $result['missing_source_metrics']);
    }

    public function test_arabic_thousands_and_decimal_separators_keep_their_value(): void
    {
        $source = 'وفرت ٥٠٬٠٠٠ ريال بنسبة ٣٥٫٥٪';

        $missing = $this->check('لا توجد أرقام هنا', $source)['missing_source_metrics'];
        $this->assertSame(['Source CV metric: 50,000 ريال', 'Source CV metric: 35.5٪'], $missing);

        $this->assertTrue($this->check('Saved 50,000 ريال by 35.5%', $source)['passed']);
        $this->assertTrue($this->check('وفرت ٥٠٬٠٠٠ ريال بنسبة ٣٥٫٥٪', $source)['passed']);
        $this->assertFalse($this->check('وفرت 50 ريال بنسبة 35%', $source)['passed']);
    }

    public function test_arabic_separators_in_gap_metric_answers_are_normalized(): void
    {
        $gap = ['metric_answers' => [['metric' => '٥٠٬٠٠٠ ريال']]];

        $this->assertFalse($this->check('Saved 50 SAR', '', $gap)['passed']);
        $this->assertTrue($this->check('Saved 50,000 ريال', '', $gap)['passed']);
    }

    public function test_a_scaled_gap_answer_needs_its_scale_in_the_markdown(): void
    {
        $gap = ['metric_answers' => [['metric' => 'grew revenue 5M']]];

        $this->assertFalse($this->check('Revenue grew 5 years', '', $gap)['passed']);
        $this->assertTrue($this->check('Revenue grew 5M', '', $gap)['passed']);
    }

    public function test_fabricated_count_after_a_year_range_is_flagged_in_generated_cv(): void
    {
        $checker = new PostGenerationInvariantChecker;

        foreach (['2021-2023 999 users', '٢٠٢١–٢٠٢٣ ٩٩٩ users', '2021-23 999 users', '2021 - Present 999 users'] as $markdown) {
            $result = $checker->checkGeneratedCv($markdown, ['experience_input' => 'Backend dev 2021-2023']);
            $this->assertFalse($result['passed'], $markdown);
            $this->assertSame(['Unverified metric not in input: 999 users'], $result['fabricated_metrics'], $markdown);
        }

        $this->assertTrue($checker->checkGeneratedCv('2021-2023 999 users', ['experience_input' => 'Backend dev 2021-2023, 999 users'])['passed']);
    }

    #[DataProvider('bareLargeNumbers')]
    public function test_a_bare_large_count_is_not_hidden_as_a_phone_in_generated_cv(string $digits): void
    {
        $result = (new PostGenerationInvariantChecker)->checkGeneratedCv("Reached {$digits} users", ['experience_input' => 'Backend dev']);

        $this->assertSame(["Unverified metric not in input: {$digits} users"], $result['fabricated_metrics']);
    }

    #[DataProvider('formattedPhones')]
    public function test_formatted_phones_and_year_ranges_are_not_metrics_in_generated_cv(string $phone): void
    {
        $result = (new PostGenerationInvariantChecker)->checkGeneratedCv(
            "Call {$phone}. Worked 2019-2023.",
            ['experience_input' => 'Backend dev'],
        );

        $this->assertTrue($result['passed'], json_encode($result['fabricated_metrics']));
    }

    #[DataProvider('percentRanges')]
    public function test_percent_ranges_are_compared_by_bound_in_generated_cv(string $a, string $b): void
    {
        $checker = new PostGenerationInvariantChecker;

        $this->assertTrue($checker->checkGeneratedCv("Grew {$a}-{$b}%", ['experience_input' => "Grew {$a}-{$b}%"])['passed']);
        $this->assertFalse($checker->checkGeneratedCv("Grew {$a}-{$b}%", ['experience_input' => "Grew {$b}%"])['passed']);
        // Source ranges must survive in the generated CV.
        $this->assertFalse($checker->checkGeneratedCv('Grew', ['experience_input' => "Grew {$a}-{$b}%"])['passed']);
    }

    /** @return array<string, array{string, string}> keyword, host text that merely contains it */
    public static function embeddedKeywords(): array
    {
        return [
            'AI in email training' => ['AI', 'email training'],
            'R in email training' => ['R', 'email training'],
            'Go in going' => ['Go', 'Currently going to market'],
            'C in cat' => ['C', 'Managed a cat shelter'],
            'SQL in nosql' => ['SQL', 'Used NoSQL stores'],
            'Java in javascript' => ['Java', 'Wrote JavaScript'],
            'digits' => ['10', 'Reached 2100 users'],
            'C++ in C+++' => ['C++', 'Wrote C+++ code'],
            'embedded after a letter, non-ASCII' => ['AI', 'Réunion AIs'],
        ];
    }

    #[DataProvider('embeddedKeywords')]
    public function test_confirmed_keywords_do_not_match_inside_longer_words(string $keyword, string $host): void
    {
        $result = $this->check($host, '', ['confirmed_keywords' => [$keyword]]);

        $this->assertFalse($result['passed']);
        $this->assertSame(["Confirmed keyword: {$keyword}"], $result['missing_gap_answers']);
    }

    /** @return array<string, array{string, string}> */
    public static function standaloneKeywords(): array
    {
        return [
            'AI sentence' => ['AI', 'Built AI products'],
            'AI parens' => ['AI', 'Skills (AI)'],
            'R list' => ['R', 'Python, R, SQL'],
            'R bullet' => ['R', '- R'],
            'AI hyphen' => ['AI', 'AI-driven design'],
            'case-insensitive' => ['ai', 'Built AI products'],
            'C++' => ['C++', 'Wrote C++ and Rust'],
            'C#' => ['C#', 'Wrote C# services'],
            '.NET leading dot' => ['.NET', 'Built ASP.NET services'],
            'Node.js' => ['Node.js', 'Built Node.js services.'],
            'multi-word' => ['machine learning', 'Applied machine learning daily'],
            'arabic' => ['بايثون', 'مهارات: بايثون، SQL'],
            'arabic clitic prefix' => ['بايثون', 'عملت بـ وبايثون'],
            'arabic + latin edge' => ['SQL', 'قواعد بيانات SQL'],
        ];
    }

    #[DataProvider('standaloneKeywords')]
    public function test_confirmed_keywords_match_as_whole_tokens(string $keyword, string $host): void
    {
        $result = $this->check($host, '', ['confirmed_keywords' => [$keyword]]);

        $this->assertTrue($result['passed'], json_encode($result['missing_gap_answers']));
    }

    public function test_employment_years_are_matched_on_digit_boundaries(): void
    {
        $gap = ['experience_dates' => '٢٠٢١ - ٢٠٢٣'];

        $this->assertSame(
            ['Employment date year: 2021 (from ٢٠٢١ - ٢٠٢٣)', 'Employment date year: 2023 (from ٢٠٢١ - ٢٠٢٣)'],
            $this->check('Order 120210 and 920230', '', $gap)['missing_gap_answers'],
        );
        $this->assertTrue($this->check('Worked ٢٠٢١ to 2023', '', $gap)['passed']);
    }
}
