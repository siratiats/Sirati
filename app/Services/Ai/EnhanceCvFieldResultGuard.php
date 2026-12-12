<?php

namespace App\Services\Ai;

use App\Support\ArabicIndicDigits;

final class EnhanceCvFieldResultGuard
{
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

        preg_match_all('/(?<!\d)(?:19|20)\d{2}(?!\d)|(?<!\d)\d{1,2}[\/-]\d{1,2}[\/-]\d{2,4}(?!\d)/u', $enhanced, $dateMatches);
        foreach (array_unique($dateMatches[0] ?? []) as $date) {
            if (! str_contains($normalizedDraft, ArabicIndicDigits::normalize($date))) {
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

    /** @return list<string> */
    private function metrics(string $text): array
    {
        $normalized = ArabicIndicDigits::normalize($text);
        // Strip phone numbers and standalone 4-digit years / MM-YYYY dates.
        $cleaned = preg_replace('/\+?\d[\d \t\-().]{7,}\d/u', ' ', $normalized) ?? $normalized;
        $cleaned = preg_replace('/(?<!\d)\d{1,2}[\/-]\d{2,4}(?!\d)/u', ' ', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\b(?:19|20)\d{2}\b/u', ' ', $cleaned) ?? $cleaned;

        preg_match_all(
            '/(?:\d+(?:,\d+)*(?:\.\d+)?\s*[%٪]|\$\s*\d+(?:,\d+)*(?:\.\d+)?(?:\s*[kKmMbB]\b)?|\b\d+(?:,\d+)*(?:\.\d+)?\+(?!\d)|\b\d+(?:,\d+)*(?:\.\d+)?\s*(?:SAR|USD|AED|EUR|K|M|B|x|X|ريال|دولار|ألف|مليون|مستخدم|مستخدمين|عميل|عملاء|مشروع|مشاريع|موظف|موظفين|فريق|ساعة|ساعات|يوم|أيام|أسبوع|شهر|أشهر|سنوات|سنة|users?|clients?|customers?|projects?|teams?|members?|engineers?|hours?|days?|weeks?|months?|years?)\b)/iu',
            $cleaned,
            $matches,
        );

        return array_values(array_unique(array_filter(array_map('trim', $matches[0] ?? []))));
    }

    private function containsMetric(string $metric, string $normalizedDraft, string $compactDraft): bool
    {
        if (! preg_match('/\d+(?:,\d+)*(?:\.\d+)?/u', $metric, $m)) {
            return true;
        }
        $core = str_replace(',', '', $m[0]);
        $quoted = preg_quote($core, '/');

        if (str_contains($metric, '%') || str_contains($metric, '٪')) {
            $percentDraft = str_replace('٪', '%', $compactDraft);

            return (bool) preg_match('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)\s*%/u', $percentDraft);
        }

        if (str_contains($metric, '$')) {
            if (preg_match('/\$\s*\d+(?:,\d+)*(?:\.\d+)?\s*([kmb])\b/iu', $metric, $scaleMatch)) {
                return (bool) preg_match('/\$\s*'.$quoted.'\s*'.strtolower($scaleMatch[1]).'\b/iu', $compactDraft);
            }

            return (bool) preg_match('/\$\s*'.$quoted.'(?!\d)(?!\.\d)/iu', $compactDraft);
        }

        return (bool) preg_match('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)/u', $compactDraft);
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
