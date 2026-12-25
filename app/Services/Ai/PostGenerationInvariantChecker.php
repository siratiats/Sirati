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
    /** Marks an issue as an invented number (to remove), as opposed to a dropped fact (to restore). */
    public const UNVERIFIED_PREFIX = 'Unverified metric not in input: ';

    /** A plain or comma-grouped number with an optional decimal part (digits already ASCII). */
    private const NUM = '\d+(?:,\d+)*(?:\.\d+)?';

    /** Unicode-aware "end of word" guard (`\b` is not reliable around Arabic marks). */
    private const TERM = '(?![\p{L}\p{M}\p{N}_])';

    /** Magnitude suffixes that change what a number means (`5K` is not `5 years`). */
    private const SCALES = 'k|m|b|x|×|thousand|million|billion|ألف|مليون|مليار';

    /** Non-scale unit words/currencies that can follow a number. */
    private const UNITS = 'SAR|USD|AED|EUR|ريال|دولار|مستخدمين|مستخدم|عملاء|عميل|مشاريع|مشروع|موظفين|موظف|فريق|ساعات|ساعة|أيام|يوم|أسبوع|أشهر|شهر|سنوات|سنة|users?|clients?|customers?|projects?|teams?|members?|engineers?|hours?|days?|weeks?|months?|years?';

    /**
     * What a counted number refers to. Two numbers support each other only when they are the same
     * amount of the same thing: "12 clients" is no evidence for "12 engineers".
     */
    private const CLAIM_KINDS = [
        'people' => 'members?|employees?|engineers?|developers?|nurses?|agents?|staff|people|persons?|teams?|موظفين|موظف|أعضاء|عضو|أفراد|فرد|أشخاص|شخص|مهندسين|مهندس|مطورين|مطور|فرق|فريق',
        'audience' => 'users?|clients?|customers?|patients?|students?|subscribers?|visitors?|beneficiaries|مستخدمين|مستخدم|عملاء|عميل|مرضى|مريض|طلاب|طالب|مشتركين|مشترك|زوار|زائر|مستفيدين|مستفيد',
        'project' => 'projects?|مشاريع|مشروع',
        'hour' => 'hours?|hrs?|ساعات|ساعة',
        'day' => 'days?|أيام|يوم',
        'week' => 'weeks?|أسابيع|أسبوع',
        'month' => 'months?|أشهر|شهور|شهر',
        'year' => 'years?|yrs?|سنوات|سنة|أعوام|عام(?!ل)',
        'SAR' => 'SAR|riyals?|ريال|ر\.س',
        'USD' => 'USD|dollars?|دولار',
        'AED' => 'AED|dirhams?|درهم',
        'EUR' => 'EUR|euros?|يورو',
        'x' => 'times|fold|أضعاف|ضعف',
        // Countable work with no closer category: the number must exist, whatever it counted.
        'any' => 'transactions?|orders?|requests?|tickets?|calls?|cases?|accounts?|sites?|branches|branch|stores?|beds?|reports?|campaigns?|contracts?|invoices?|products?|countries|cities|معاملات|معاملة|طلبات|طلب|تذاكر|تذكرة|مكالمات|مكالمة|حالات|حالة|حسابات|حساب|مواقع|موقع|فروع|فرع|متاجر|متجر|أسرة|سرير|تقارير|تقرير|حملات|حملة|عقود|عقد|فواتير|فاتورة|منتجات|منتج|دول|مدن',
    ];

    private const CURRENCY_SIGNS = ['$' => 'USD', '€' => 'EUR', 'usd' => 'USD', 'sar' => 'SAR', 'aed' => 'AED', 'eur' => 'EUR', 'ر.س' => 'SAR'];

    /** Numbers users write as words; read from their facts only ("خمس سنوات" supports "5 سنوات"). */
    private const NUMBER_WORDS = [
        1 => 'one', 2 => 'two|double|doubled|اثنان|اثنين|اثنتين', 3 => 'three|triple|tripled|ثلاث[ةه]?', 4 => 'four|[أا]ربع[ةه]?',
        5 => 'five|خمس[ةه]?', 6 => 'six|ست[ةه]?', 7 => 'seven|سبع[ةه]?', 8 => 'eight|ثماني?[ةه]?', 9 => 'nine|تسع[ةه]?',
        10 => 'ten|عشر[ةه]?', 11 => 'eleven', 12 => 'twelve|dozen', 15 => 'fifteen', 20 => 'twenty|عشر(?:ون|ين)', 30 => 'thirty|ثلاث(?:ون|ين)',
        40 => 'forty|[أا]ربع(?:ون|ين)', 50 => 'fifty|خمس(?:ون|ين)', 60 => 'sixty|ست(?:ون|ين)', 70 => 'seventy|سبع(?:ون|ين)',
        80 => 'eighty|ثمان(?:ون|ين)', 90 => 'ninety|تسع(?:ون|ين)', 100 => 'hundred|مئ[ةه]|مائ[ةه]', 200 => 'مئت(?:ان|ين)|مائت(?:ان|ين)',
    ];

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

        $experienceFactText = trim(implode("\n", array_filter([
            (string) ($payload['experience_input'] ?? ''),
            (string) ($payload['projects_input'] ?? ''),
        ])));

        $missingSourceMetrics = $this->findMissingSourceMetrics($experienceFactText, $normalizedMarkdown, $compactMarkdown);

        $fabricatedMetrics = array_map(
            static fn (string $claim): string => self::UNVERIFIED_PREFIX.$claim,
            $this->unsupportedClaims($cvMarkdown, $userFactText, (string) ($payload['experience_input'] ?? '')),
        );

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
     * Numeric claims in $text that $facts do not support. Dates and phone numbers are never
     * evidence, and a claim needs the same amount of the same thing. "N years" is also supported
     * by the time actually worked according to the dates in $experienceFacts.
     *
     * @return list<string> the claims as written, without duplicates
     */
    public function unsupportedClaims(string $text, string $facts, string $experienceFacts = ''): array
    {
        $claims = $this->numericClaims($text);
        if ($claims === []) {
            return [];
        }

        $evidence = $this->numericClaims($this->numberWordsToDigits($facts), bareNumbers: true);
        $yearsWorked = $this->yearsWorked($experienceFacts);
        $unsupported = [];

        foreach ($claims as $claim) {
            if ($claim['kind'] === 'year' && $claim['value'] <= $yearsWorked) {
                continue;
            }
            foreach ($evidence as $fact) {
                if (abs($fact['value'] - $claim['value']) < 0.000001 * max(1.0, $claim['value'])
                    && $this->sameKind($claim['kind'], $fact['kind'])) {
                    continue 2;
                }
            }
            $unsupported[$claim['token']] = true;
        }

        return array_map('strval', array_keys($unsupported));
    }

    /**
     * $markdown without the claims $facts do not support: the whole bullet, or the sentence of a
     * paragraph, goes; a header line only loses the number. A section left empty loses its heading,
     * so it can never blank out what the user wrote there.
     *
     * @return array{markdown: string, removed: list<string>}
     */
    public function withoutUnsupportedClaims(string $markdown, string $facts, string $experienceFacts = ''): array
    {
        $removed = [];
        $kept = [];

        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            $claims = $this->unsupportedClaims($line, $facts, $experienceFacts);
            if ($claims === []) {
                $kept[] = $line;

                continue;
            }

            if (preg_match('/^\s*[-*•–—]\s+/u', $line) === 1) {
                $removed[] = trim($line);

                continue;
            }

            if (str_contains($line, '|') || preg_match('/^\s*#/u', $line) === 1) {
                $removed = [...$removed, ...$claims];
                $kept[] = rtrim((string) preg_replace('/\h{2,}/u', ' ', str_replace($claims, '', $line)));

                continue;
            }

            $sentences = [];
            foreach (preg_split('/(?<=[.!?؟])\s+/u', $line) ?: [$line] as $sentence) {
                if ($this->unsupportedClaims($sentence, $facts, $experienceFacts) === []) {
                    $sentences[] = $sentence;
                } else {
                    $removed[] = trim($sentence);
                }
            }
            if ($sentences !== []) {
                $kept[] = implode(' ', $sentences);
            }
        }

        $result = implode("\n", $kept);
        if ($removed !== []) {
            $result = (string) preg_replace('/^##\h+[^\n]*\n\s*(?=##\h|\z)/mu', '', $result."\n");
        }

        return ['markdown' => trim($result), 'removed' => $removed];
    }

    /**
     * Numbers that claim something: an amount of money, a percentage, a multiplier, a scaled or
     * "N+" number, or a count of a known thing. With $bareNumbers every number is returned.
     *
     * @return list<array{token: string, value: float, kind: string|null}>
     */
    private function numericClaims(string $text, bool $bareNumbers = false): array
    {
        static $kindPattern = null, $pattern = null;
        if ($pattern === null) {
            $kindPattern = implode('|', array_map(
                static fn (string $kind, string $words): string => "(?<k_{$kind}>{$words})",
                array_keys(self::CLAIM_KINDS),
                self::CLAIM_KINDS,
            ));
            // A digit glued to a Latin letter is a name, not an amount: "B2B", "S3", "M365".
            $pattern = '/(?:(?<sign>[$€]|(?<!\p{L})(?:SAR|USD|AED|EUR|ر\.س))\h*|(?<![\p{Latin}\p{N}.,_]))(?<num>'.self::NUM.')(?<plus>\+(?!\d))?'
                .'(?:\h*(?<scale>'.self::SCALES.')'.self::TERM.')?'
                .'(?:\h*(?:(?<percent>%)|(?:'.$kindPattern.')'.self::ARABIC_SUFFIX.self::TERM.'))?/iu';
        }

        $text = $this->expandRanges($this->stripNonMetricNumbers($this->percentWordsToSign($text)));

        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $claims = [];
        foreach ($matches as $m) {
            $value = (float) str_replace(',', '', (string) $m['num']);
            $kind = null;
            foreach (array_keys(self::CLAIM_KINDS) as $name) {
                if (($m['k_'.$name] ?? null) !== null) {
                    $kind = $name;
                    break;
                }
            }
            if (($m['sign'] ?? null) !== null) {
                $kind = self::CURRENCY_SIGNS[mb_strtolower($m['sign'])];
            }
            if (($m['percent'] ?? null) !== null) {
                $kind = '%';
            }
            $scale = self::SCALE_CANON[mb_strtolower((string) ($m['scale'] ?? ''))] ?? '';
            if ($scale === 'x') {
                $kind = 'x';
            }
            $value *= ['k' => 1e3, 'm' => 1e6, 'b' => 1e9][$scale] ?? 1;

            if ($bareNumbers || $kind !== null || $scale !== '' || ($m['plus'] ?? null) !== null) {
                $claims[] = ['token' => trim((string) $m[0]), 'value' => $value, 'kind' => $kind === 'any' ? null : $kind];
            }
        }

        return $claims;
    }

    /** A number without a stated kind can support any count or amount, never a percentage or multiplier. */
    private function sameKind(?string $claim, ?string $fact): bool
    {
        return $claim === $fact
            || (($claim === null || $fact === null) && ! in_array('%', [$claim, $fact], true) && ! in_array('x', [$claim, $fact], true));
    }

    private function percentWordsToSign(string $text): string
    {
        $text = str_replace('٪', '%', ArabicIndicDigits::normalize($text));

        return preg_replace('/(?<=\d)\h*(?:percent|per\h+cent|بالمئ[ةه]|بالمائ[ةه]|في\h+المئ[ةه]|في\h+المائ[ةه])'.self::TERM.'/iu', '%', $text) ?? $text;
    }

    private function numberWordsToDigits(string $facts): string
    {
        // Before "مئة" becomes 100: "25 في المئة" is a percentage.
        $facts = $this->percentWordsToSign($facts);
        // Arabic duals carry the number in the noun itself.
        $facts = preg_replace(
            ['/(?<!\p{L})(?:و|ل|ب)?(?:سنت(?:ين|ان)|عام(?:ين|ان))(?!\p{L})/u', '/(?<!\p{L})(?:و|ل|ب)?شهر(?:ين|ان)(?!\p{L})/u'],
            ['2 سنوات', '2 أشهر'],
            $facts,
        ) ?? $facts;
        // "tripled" / "ضاعفت" state a multiplier; keep the plain number too for "three".
        $facts = preg_replace(['/\b(?:doubled?|twice)\b/iu', '/\btripled?\b/iu', '/(?<!\p{L})(?:و)?ضاعفت(?!\p{L})/u'], ['2x', '3x', '2x'], $facts) ?? $facts;

        // Longest wording first, so "sixty" / "ستين" is never read as "six" / "ست".
        foreach (array_reverse(self::NUMBER_WORDS, true) as $number => $words) {
            $facts = preg_replace('/(?<!\p{L})(?:و|ل|ب|ال)?(?:'.$words.')(?!\p{L})/iu', (string) $number, $facts) ?? $facts;
        }

        return $facts;
    }

    /** Whole years between the first and last year in the work history (an open role runs to today). */
    private function yearsWorked(string $experienceFacts): int
    {
        $text = ArabicIndicDigits::normalize($experienceFacts);
        preg_match_all('/(?<![\d.,])(?:19|20)\d{2}(?!\d)(?![.,]\d)(?!'.$this->tail().')/iu', $text, $matches);
        $years = array_map('intval', $matches[0]);
        if (preg_match('/(?<!\p{L})(?:present|current|now|ongoing|الآن|الحاضر|حاليا|حاليًا|حالياً)(?!\p{L})/iu', $text) === 1) {
            $years[] = (int) date('Y');
        }

        return $years === [] ? 0 : max($years) - min($years);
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
