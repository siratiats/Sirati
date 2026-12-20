<?php

namespace App\Services\Ai;

use App\Support\ArabicIndicDigits;

final class EnhanceCvFieldResultGuard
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

    /** @param array<string, mixed> $result
     *  @return array{
     *      enhanced_text: string,
     *      changes_made: list<string>,
     *      missing_facts: list<string>,
     *      ats_keywords_added: list<string>,
     *      unverified_claims: list<array{text: string, kind: 'date'|'employer'|'metric'}>
     *  }
     */
    public function enforce(array $result, string $draft, string $language): array
    {
        $enhanced = (string) ($result['enhanced_text'] ?? '');
        $missing = $this->strings($result['missing_facts'] ?? []);
        $unsupported = [];
        $claims = $this->claims($result['unverified_claims'] ?? []);
        $normalizedDraft = ArabicIndicDigits::normalize($draft);
        $compactDraft = preg_replace('/(?<=\d),(?=\d)/u', '', $normalizedDraft) ?? $normalizedDraft;
        $compactDraft = $this->expandRanges($compactDraft);

        // Dates are matched on the digit-normalized text so `٢٠٢٣` is checked like `2023`.
        $normalizedEnhanced = ArabicIndicDigits::normalize($enhanced);
        preg_match_all('/(?<![\d.,])(?:19|20)\d{2}(?!\d)(?![.,]\d)|(?<![\d.,])\d{1,2}[\/-]\d{1,2}[\/-]\d{2,4}(?!\d)/u', $normalizedEnhanced, $dateMatches);
        foreach (array_unique($dateMatches[0] ?? []) as $date) {
            if (! preg_match('/(?<!\d)'.preg_quote($date, '/').'(?!\d)/u', $normalizedDraft)) {
                $unsupported[] = $language === 'en'
                    ? "Confirm and add the date {$date}; it was not in your draft."
                    : "أكد وأضف التاريخ {$date}؛ فهو غير موجود في مسودتك.";
                $claims[] = ['text' => $date, 'kind' => 'date'];
            }
        }

        foreach ($this->metrics($enhanced) as $metric) {
            if (! $this->containsMetric($metric, $normalizedDraft, $compactDraft)) {
                $unsupported[] = $language === 'en'
                    ? "Confirm or supply the metric ({$metric}); it was not in your draft."
                    : "أكد أو أدخل الرقم ({$metric}) بنفسك؛ فهو غير موجود في مسودتك.";
                $claims[] = ['text' => $metric, 'kind' => 'metric'];
            }
        }

        foreach ($this->employers($enhanced) as $employer) {
            if ($employer !== '' && ! $this->containsFolded($draft, $employer)) {
                $unsupported[] = $language === 'en'
                    ? "Supply the employer name ({$employer}) before adding it."
                    : "أضف اسم جهة العمل ({$employer}) بنفسك قبل إدراجه.";
                $claims[] = ['text' => $employer, 'kind' => 'employer'];
            }
        }

        return [
            'enhanced_text' => $enhanced,
            'changes_made' => $this->strings($result['changes_made'] ?? []),
            'missing_facts' => array_values(array_unique([...$missing, ...$unsupported])),
            'ats_keywords_added' => $this->strings($result['ats_keywords_added'] ?? []),
            'unverified_claims' => $this->uniqueClaims($claims),
        ];
    }

    /** @return list<string> */
    private function strings(mixed $values): array
    {
        return is_array($values)
            ? array_values(array_filter(array_map(
                static fn (mixed $value): string => trim((string) $value),
                $values,
            )))
            : [];
    }

    /** @return list<array{text: string, kind: 'date'|'employer'|'metric'}> */
    private function claims(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $claims = [];
        foreach ($values as $value) {
            if (! is_array($value)) {
                continue;
            }

            $text = trim((string) ($value['text'] ?? ''));
            $kind = (string) ($value['kind'] ?? '');
            if ($text !== '' && in_array($kind, ['date', 'employer', 'metric'], true)) {
                $claims[] = ['text' => $text, 'kind' => $kind];
            }
        }

        return $claims;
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

    /** @return list<string> */
    private function metrics(string $text): array
    {
        $cleaned = $this->expandRanges($this->stripNonMetricNumbers(ArabicIndicDigits::normalize($text)));

        $num = self::NUM;
        $pattern = '/(?:'
            .'(?<![\d.,])'.$num.'\s*[%٪]'
            .'|\$\s*'.$num.'(?:\s*(?:k|m|b|thousand|million|billion)'.self::TERM.')?'
            .'|(?<![\d.,])'.$num.'\+(?!\d)'
            .'|(?<![\d.,])'.$num.'\s*(?:'.self::SCALES.'|'.self::UNITS.')'.self::ARABIC_SUFFIX.self::TERM
            .')/iu';
        preg_match_all($pattern, $cleaned, $matches);

        return array_values(array_unique(array_filter(array_map('trim', $matches[0] ?? []))));
    }

    private function containsMetric(string $metric, string $normalizedDraft, string $compactDraft): bool
    {
        if (! preg_match('/'.self::NUM.'/u', $metric, $m, PREG_OFFSET_CAPTURE)) {
            return true;
        }
        $core = str_replace(',', '', $m[0][0]);
        $quoted = preg_quote($core, '/');
        // `5M` and `5 years` share a number but not a meaning: the scale must agree.
        $scale = $this->scaleAt($metric, $m[0][1] + strlen($m[0][0]));

        if (str_contains($metric, '%') || str_contains($metric, '٪')) {
            $percentDraft = str_replace('٪', '%', $compactDraft);

            return (bool) preg_match('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)\s*%/u', $percentDraft);
        }

        if (str_contains($metric, '$')) {
            return $this->hasNumberWithScale('/\$\s*'.$quoted.'(?!\d)(?!\.\d)/u', $compactDraft, $scale);
        }

        return $this->hasNumberWithScale('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)/u', $compactDraft, $scale);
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

    /** Canonical magnitude (`k`/`m`/`b`/`x`) directly after a number at `$byteOffset`, or `''`. */
    private function scaleAt(string $text, int $byteOffset): string
    {
        $pattern = '/\G[ \t]*('.self::SCALES.')'.self::TERM.'/iu';
        if (preg_match($pattern, $text, $m, 0, $byteOffset) !== 1) {
            return '';
        }

        return self::SCALE_CANON[mb_strtolower($m[1], 'UTF-8')] ?? '';
    }

    /** @return list<string> */
    private function employers(string $text): array
    {
        preg_match_all(
            '/(?:\bat|\bfor)\s+((?:\p{Lu}[\p{L}&.\-]*)(?:\s+\p{Lu}[\p{L}&.\-]*){0,3})/u',
            $text,
            $englishMatches,
        );
        preg_match_all(
            '/(?:في\s+شركة|لدى\s+شركة)\s+([^\s،,.؛;\r\n]+(?:\s+[^\s،,.؛;\r\n]+){0,3})/u',
            $text,
            $arabicMatches,
        );

        $nonEmployers = [
            'january', 'february', 'march', 'april', 'may', 'june', 'july',
            'august', 'september', 'october', 'november', 'december',
            'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday',
            'php', 'python', 'laravel', 'react', 'flutter', 'dart', 'sql', 'mysql', 'aws',
            'api', 'kpi', 'ats', 'crm', 'erp', 'seo', 'ui', 'ux', 'hr', 'ai', 'ml',
            'scale', 'production', 'enterprise', 'internal', 'external', 'remote', 'hybrid',
        ];

        $englishFiltered = array_filter(
            $englishMatches[1] ?? [],
            static fn (string $candidate): bool => ! in_array(mb_strtolower(trim($candidate), 'UTF-8'), $nonEmployers, true),
        );

        return array_values(array_unique(array_filter(array_map(
            static fn (string $employer): string => trim($employer),
            [...$englishFiltered, ...($arabicMatches[1] ?? [])],
        ))));
    }

    /**
     * @param  list<array{text: string, kind: 'date'|'employer'|'metric'}>  $claims
     * @return list<array{text: string, kind: 'date'|'employer'|'metric'}>
     */
    private function uniqueClaims(array $claims): array
    {
        $unique = [];
        foreach ($claims as $claim) {
            $unique[$claim['kind']."\0".$claim['text']] = $claim;
        }

        return array_values($unique);
    }

    private function containsFolded(string $haystack, string $needle): bool
    {
        return str_contains(
            mb_strtolower($haystack, 'UTF-8'),
            mb_strtolower($needle, 'UTF-8'),
        );
    }
}
