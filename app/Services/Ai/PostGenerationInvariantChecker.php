<?php

namespace App\Services\Ai;

use App\Support\ArabicIndicDigits;

/**
 * Deterministic post-generation invariant checker for `enhance_from_analysis`.
 *
 * Verifies that factual numeric metrics from the source CV and user-supplied
 * `gap_answers` (LinkedIn, experience dates, metric answers, confirmed keywords)
 * were not silently dropped by the LLM.
 */
final class PostGenerationInvariantChecker
{
    /** A plain or comma-grouped number with an optional decimal part (digits already ASCII). */
    private const NUM = '\d+(?:,\d+)*(?:\.\d+)?';

    /** Unicode-aware "end of word" guard (`\b` is not reliable around Arabic marks). */
    private const TERM = '(?![\p{L}\p{M}\p{N}_])';

    /** Magnitude suffixes that change what a number means (`5K` is not `5 years`). */
    private const SCALES = 'k|m|b|x|×|thousand|million|billion|ألف|مليون|مليار';

    /** Non-scale unit words/currencies that can follow a number. */
    private const UNITS = 'SAR|USD|AED|EUR|ريال|دولار|مستخدمين|مستخدم|عملاء|عميل|مشاريع|مشروع|موظفين|موظف|فريق|ساعات|ساعة|أيام|يوم|أسبوع|أشهر|شهر|سنوات|سنة|users?|clients?|customers?|projects?|teams?|members?|engineers?|hours?|days?|weeks?|months?|years?';

    /** Arabic accusative/tanween endings (`مستخدماً`, `مستخدمًا`, `مستخدما`) plus trailing harakat. */
    private const ARABIC_SUFFIX = '(?:\x{064B}ا|ا)?[\x{064B}-\x{0652}]*';

    private const SCALE_CANON = [
        'k' => 'k', 'thousand' => 'k', 'ألف' => 'k',
        'm' => 'm', 'million' => 'm', 'مليون' => 'm',
        'b' => 'b', 'billion' => 'b', 'مليار' => 'b',
        'x' => 'x', '×' => 'x',
    ];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     passed: bool,
     *     missing_source_metrics: list<string>,
     *     missing_gap_answers: list<string>,
     *     all_missing: list<string>
     * }
     */
    public function check(string $cvMarkdown, array $payload): array
    {
        $normalizedMarkdown = $this->normalizeForSearch($cvMarkdown);
        $compactMarkdown = $this->stripNumberFormatting($normalizedMarkdown);

        $context = is_array($payload['enhancement_context'] ?? null) ? $payload['enhancement_context'] : [];
        $sourceResumeText = (string) ($context['resume_text'] ?? '');
        $gapAnswers = is_array($context['gap_answers'] ?? null) ? $context['gap_answers'] : [];

        $missingSourceMetrics = $this->findMissingSourceMetrics($sourceResumeText, $normalizedMarkdown, $compactMarkdown);
        $missingGapAnswers = $this->findMissingGapAnswers($gapAnswers, $normalizedMarkdown, $compactMarkdown);

        $allMissing = array_values(array_unique([
            ...$missingSourceMetrics,
            ...$missingGapAnswers,
        ]));

        return [
            'passed' => $allMissing === [],
            'missing_source_metrics' => $missingSourceMetrics,
            'missing_gap_answers' => $missingGapAnswers,
            'all_missing' => $allMissing,
        ];
    }

    /**
     * Deterministic invariant checker for `generate_cv` (H10): ensures
     * user-supplied experience/project metrics aren't dropped AND flags any
     * metrics/percentages/currencies in `cv_markdown` not present in user inputs.
     *
     * Note: `job_description_input` is intentionally excluded from user facts
     * so numbers from a job ad cannot leak into fabricated resume claims.
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     passed: bool,
     *     fabricated_metrics: list<string>,
     *     missing_source_metrics: list<string>,
     *     all_issues: list<string>
     * }
     */
    public function checkGeneratedCv(string $cvMarkdown, array $payload): array
    {
        $normalizedMarkdown = $this->normalizeForSearch($cvMarkdown);
        $compactMarkdown = $this->stripNumberFormatting($normalizedMarkdown);

        $userFactParts = [];
        foreach ([
            'summary_input',
            'skills_input',
            'experience_input',
            'education_input',
            'certifications_input',
            'languages_input',
            'projects_input',
        ] as $key) {
            $value = trim((string) ($payload[$key] ?? ''));
            if ($value !== '') {
                $userFactParts[] = $value;
            }
        }
        $userFactText = implode("\n", $userFactParts);
        $normalizedUserFacts = $this->normalizeForSearch($userFactText);
        $compactUserFacts = $this->stripNumberFormatting($normalizedUserFacts);

        $experienceFactText = trim(implode("\n", array_filter([
            (string) ($payload['experience_input'] ?? ''),
            (string) ($payload['projects_input'] ?? ''),
        ])));

        $missingSourceMetrics = $this->findMissingSourceMetrics($experienceFactText, $normalizedMarkdown, $compactMarkdown);

        $fabricatedMetrics = [];
        foreach ($this->extractMetricTokens($cvMarkdown) as $entry) {
            if (! $this->containsNumericToken($entry['token'], $entry['core'], $normalizedUserFacts, $compactUserFacts)) {
                $fabricatedMetrics[] = "Unverified metric not in input: {$entry['token']}";
            }
        }

        $allIssues = array_values(array_unique([
            ...$fabricatedMetrics,
            ...$missingSourceMetrics,
        ]));

        return [
            'passed' => $allIssues === [],
            'fabricated_metrics' => $fabricatedMetrics,
            'missing_source_metrics' => $missingSourceMetrics,
            'all_issues' => $allIssues,
        ];
    }

    /**
     * Extract factual numeric metrics (%, currency, multipliers, counts with units)
     * from text.
     *
     * @return list<array{token: string, core: string, signature: string}>
     */
    private function extractMetricTokens(string $sourceText): array
    {
        if (trim($sourceText) === '') {
            return [];
        }

        // Dates (year ranges, month-year, standalone years) and formatted phones are not
        // metrics; they are stripped in that order so a year range never swallows a
        // following count (`2021-2023 999 users`).
        $cleaned = $this->expandRanges($this->stripNonMetricNumbers(ArabicIndicDigits::normalize($sourceText)));

        $num = self::NUM;
        $pattern = '/(?:'
            .'(?<![\d.,])'.$num.'\s*[%٪]'
            .'|\$\s*'.$num.'(?:\s*(?:k|m|b|thousand|million|billion)'.self::TERM.')?'
            .'|(?<![\d.,])'.$num.'\+(?!\d)'
            .'|(?<![\d.,])'.$num.'\s*(?:'.self::SCALES.'|'.self::UNITS.')'.self::ARABIC_SUFFIX.self::TERM
            .')/iu';
        preg_match_all($pattern, $cleaned, $matches);

        $tokens = [];
        $seenSignatures = [];

        foreach ($matches[0] ?? [] as $rawToken) {
            $token = trim((string) $rawToken);
            $numberCore = $this->extractNumericCore($token);
            if ($numberCore === null) {
                continue;
            }
            $signature = $this->numericTokenSignature($token, $numberCore);
            if (isset($seenSignatures[$signature])) {
                continue;
            }
            $seenSignatures[$signature] = true;
            $tokens[] = [
                'token' => $token,
                'core' => $numberCore,
                'signature' => $signature,
            ];
        }

        return $tokens;
    }

    /**
     * Extract factual numeric metrics (%, currency, multipliers, counts with units)
     * from the source CV and return any missing from the generated markdown.
     *
     * @return list<string>
     */
    private function findMissingSourceMetrics(string $sourceResumeText, string $normalizedMarkdown, string $compactMarkdown): array
    {
        $missing = [];
        foreach ($this->extractMetricTokens($sourceResumeText) as $entry) {
            if (! $this->containsNumericToken($entry['token'], $entry['core'], $normalizedMarkdown, $compactMarkdown)) {
                $missing[] = "Source CV metric: {$entry['token']}";
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $gapAnswers
     * @return list<string>
     */
    private function findMissingGapAnswers(array $gapAnswers, string $normalizedMarkdown, string $compactMarkdown): array
    {
        $missing = [];

        // 1. LinkedIn
        $linkedin = trim((string) ($gapAnswers['linkedin'] ?? ''));
        if ($linkedin !== '') {
            $needle = $this->normalizeForSearch(preg_replace('#^https?://(?:www\.)?#i', '', $linkedin) ?? $linkedin);
            $needle = rtrim($needle, '/');
            if ($needle !== '' && ! str_contains($normalizedMarkdown, $needle)) {
                $missing[] = "LinkedIn URL: {$linkedin}";
            }
        }

        // 2. Experience dates (verify every 4-digit year supplied by user appears)
        $experienceDates = trim((string) ($gapAnswers['experience_dates'] ?? ''));
        if ($experienceDates !== '') {
            $normalizedDates = ArabicIndicDigits::normalize($experienceDates);
            preg_match_all('/\b(?:19|20)\d{2}\b/u', $normalizedDates, $yearMatches);
            $years = array_values(array_unique($yearMatches[0] ?? []));
            if ($years !== []) {
                foreach ($years as $year) {
                    if (! preg_match('/(?<!\d)'.preg_quote($year, '/').'(?!\d)/u', $normalizedMarkdown)) {
                        $missing[] = "Employment date year: {$year} (from {$experienceDates})";
                    }
                }
            } elseif (! str_contains($normalizedMarkdown, $this->normalizeForSearch($experienceDates))) {
                $missing[] = "Employment dates: {$experienceDates}";
            }
        }

        // 3. Metric answers
        $metricAnswers = is_array($gapAnswers['metric_answers'] ?? null) ? $gapAnswers['metric_answers'] : [];
        foreach ($metricAnswers as $answer) {
            if (! is_array($answer)) {
                continue;
            }
            $metric = trim((string) ($answer['metric'] ?? ''));
            if ($metric === '') {
                continue;
            }
            $normalizedMetric = ArabicIndicDigits::normalize($metric);
            preg_match_all(
                '/(?:\$\s*)?'.self::NUM.'(?:\s*[%٪]|\s*(?:'.self::SCALES.')'.self::TERM.')?/iu',
                $normalizedMetric,
                $tokenMatches,
            );
            $numericTokens = $tokenMatches[0] ?? [];
            if ($numericTokens !== []) {
                foreach ($numericTokens as $rawToken) {
                    $token = trim((string) $rawToken);
                    $numberCore = $this->extractNumericCore($token);
                    if ($numberCore !== null && ! $this->containsNumericToken($token, $numberCore, $normalizedMarkdown, $compactMarkdown)) {
                        $missing[] = "User metric answer: {$metric}";
                        break;
                    }
                }
            } elseif (! str_contains($normalizedMarkdown, $this->normalizeForSearch($metric))) {
                $missing[] = "User metric answer: {$metric}";
            }
        }

        // 4. Confirmed keywords
        $confirmedKeywords = is_array($gapAnswers['confirmed_keywords'] ?? null) ? $gapAnswers['confirmed_keywords'] : [];
        foreach ($confirmedKeywords as $keyword) {
            if (! is_scalar($keyword)) {
                continue;
            }
            $kw = trim((string) $keyword);
            if ($kw === '') {
                continue;
            }
            if (! $this->containsKeyword($normalizedMarkdown, $this->normalizeForSearch($kw))) {
                $missing[] = "Confirmed keyword: {$kw}";
            }
        }

        return $missing;
    }

    private function normalizeForSearch(string $text): string
    {
        $text = ArabicIndicDigits::normalize($text);
        $text = str_replace('٪', '%', $text);
        $text = mb_strtolower($text, 'UTF-8');

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }

    /** Drops thousands separators and expands ranges so both bounds of `20-30%` are searchable. */
    private function stripNumberFormatting(string $normalizedText): string
    {
        $compact = preg_replace('/(?<=\d),(?=\d)/u', '', $normalizedText) ?? $normalizedText;

        return $this->expandRanges($compact);
    }

    /**
     * A keyword must match as a whole token on every Latin/digit edge so `AI` or
     * `R` are not "found" inside `email training`. Non-cased (Arabic) edges are
     * left open because Arabic attaches clitics (`و`, `ب`, `ل`) to the word.
     */
    private function containsKeyword(string $normalizedMarkdown, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        $first = mb_substr($needle, 0, 1, 'UTF-8');
        $last = mb_substr($needle, -1, 1, 'UTF-8');
        $before = preg_match('/^[\p{Latin}\p{N}]$/u', $first) === 1 ? '(?<![\p{L}\p{M}\p{N}_])' : '';
        $after = preg_match('/^[\p{Latin}\p{N}]$/u', $last) === 1
            ? self::TERM
            : (in_array($last, ['+', '#'], true) ? '(?![\p{L}\p{M}\p{N}_+#])' : '');

        return preg_match('/'.$before.preg_quote($needle, '/').$after.'/u', $normalizedMarkdown) === 1;
    }

    /** What may follow a number to make it a metric: a percent sign, a scale or a unit word. */
    private function tail(): string
    {
        return '\s*(?:[%٪]|(?:'.self::SCALES.'|'.self::UNITS.')'.self::ARABIC_SUFFIX.self::TERM.')';
    }

    /**
     * Removes numbers that are dates or phone numbers (not metrics) from
     * digit-normalized text. Only formatted phones are removed, so a bare
     * `100000000 users` stays a metric, and a year range never glues itself to a
     * following count (`2021-2023 999 users`).
     */
    private function stripNonMetricNumbers(string $normalized): string
    {
        $tail = $this->tail();
        $dash = '[-–—−\/]';
        $presentWords = 'present|current|now|ongoing|الآن|الحاضر|حاليا|حاليًا';

        $patterns = [
            // Full dates: 12/05/2020, 2021-12-31.
            '/(?<![\d.,])\d{1,4}[\/-]\d{1,2}[\/-]\d{1,4}(?!\d)/u',
            // Year ranges: 2021-2023, 2021 – Present.
            '/(?<![\d.,])(?:19|20)\d{2}\s*'.$dash.'\s*(?:(?:19|20)\d{2}|'.$presentWords.')'.self::TERM.'/iu',
            // Abbreviated end year: 2021-23 (but not "2021-23%" / "2021-23 users").
            '/(?<![\d.,])(?:19|20)\d{2}\s*'.$dash.'\s*\d{2}(?!\d)(?!'.$tail.')/iu',
            // Formatted phones only: leading "+", grouped digits (>= 9 digits) or a long 0-prefixed number.
            '/(?<![\d.,])(?:\+\d[\d \t\-().]{6,}\d|(?=(?:[ \t\-.()]*\d){9})(?:\(\d{2,4}\)[ \t\-.]?\d{2,4}(?:[ \t\-.]?\d{2,4}){0,3}|\d{2,4}(?:[ \t\-.]\d{2,4}){2,4})|0\d{8,})(?!\d)/u',
            // Month-year: 05-2020 (month must be 1-12 and the year 4 digits, so 20-30% survives).
            '/(?<![\d.,])(?:0?[1-9]|1[0-2])[\/-](?:19|20)\d{2}(?!\d)/u',
            // Standalone years, unless the year is itself counted: "2020 users".
            '/(?<![\d.,])(?:19|20)\d{2}(?!\d)(?![.,]\d)(?!'.$tail.')/iu',
        ];

        $cleaned = $normalized;
        foreach ($patterns as $pattern) {
            $cleaned = preg_replace($pattern, ' ', $cleaned) ?? $cleaned;
        }

        return $cleaned;
    }

    /**
     * Expands `20-30%` into `20% 30%` and `5-10 years` into `5 years 10 years`
     * so both bounds of a range are verified, not only the one with the unit.
     */
    private function expandRanges(string $text): string
    {
        return preg_replace_callback(
            '/(?<![\d.,])('.self::NUM.')\s*[-–—~]\s*('.self::NUM.')(?=('.$this->tail().'))/iu',
            static fn (array $m): string => $m[1].$m[3].' '.$m[2],
            $text,
        ) ?? $text;
    }

    /** Canonical magnitude (`k`/`m`/`b`/`x`) directly after a number at `$byteOffset`, or `''`. */
    private function scaleAt(string $text, int $byteOffset): string
    {
        $pattern = '/\G[ \t]*('.self::SCALES.')'.self::TERM.'/iu';
        if (preg_match($pattern, $text, $m, 0, $byteOffset) !== 1) {
            return '';
        }

        return self::SCALE_CANON[mb_strtolower($m[1], 'UTF-8')] ?? '';
    }

    private function hasNumberWithScale(string $pattern, string $haystack, string $scale): bool
    {
        if (! preg_match_all($pattern, $haystack, $found, PREG_OFFSET_CAPTURE)) {
            return false;
        }

        foreach ($found[0] as [$text, $offset]) {
            if ($this->scaleAt($haystack, $offset + strlen($text)) === $scale) {
                return true;
            }
        }

        return false;
    }

    private function extractNumericCore(string $token): ?string
    {
        if (! preg_match('/'.self::NUM.'/u', $token, $m)) {
            return null;
        }

        return str_replace(',', '', $m[0]);
    }

    private function numericTokenSignature(string $rawToken, string $numberCore): string
    {
        if (str_contains($rawToken, '%') || str_contains($rawToken, '٪')) {
            return '%:'.$numberCore;
        }

        $scale = $this->tokenScale($rawToken);

        if (str_contains($rawToken, '$')) {
            return '$:'.$numberCore.$scale;
        }

        // `5K`, `5x` and `5 years` share a number but are different claims.
        return 'n:'.$numberCore.($scale === '' ? '' : ':'.$scale);
    }

    private function tokenScale(string $rawToken): string
    {
        if (! preg_match('/'.self::NUM.'/u', $rawToken, $m, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        return $this->scaleAt($rawToken, $m[0][1] + strlen($m[0][0]));
    }

    private function containsNumericToken(string $rawToken, string $numberCore, string $normalizedMarkdown, string $compactMarkdown): bool
    {
        $isPercent = str_contains($rawToken, '%') || str_contains($rawToken, '٪');
        $quoted = preg_quote($numberCore, '/');

        if ($isPercent) {
            return (bool) preg_match('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)\s*%/u', $compactMarkdown);
        }

        $scale = $this->tokenScale($rawToken);

        if (str_contains($rawToken, '$')) {
            return $this->hasNumberWithScale('/\$\s*'.$quoted.'(?!\d)(?!\.\d)/u', $compactMarkdown, $scale);
        }

        return $this->hasNumberWithScale('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)/u', $compactMarkdown, $scale);
    }
}
