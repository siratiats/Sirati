<?php

namespace App\Services\Ats;

use App\Services\AtsScoringService;

final class CareerPivotDetector
{
    /**
     * Detect whether the candidate's most recent role / headline belongs to a different
     * domain category than their target job title.
     *
     * @return array{
     *     is_pivot: bool,
     *     source_category: string,
     *     target_category: string,
     *     source_label_ar: string,
     *     source_label_en: string,
     *     target_label_ar: string,
     *     target_label_en: string,
     *     transferable_keywords: list<string>
     * }
     */
    public static function detect(string $resumeText, string $targetJobTitle, ?string $targetCategoryHint = null): array
    {
        $jobKeywords = AtsScoringService::jobKeywords();
        $targetCategory = ($targetCategoryHint !== null && array_key_exists($targetCategoryHint, $jobKeywords))
            ? $targetCategoryHint
            : AtsScoringService::inferCategory($targetJobTitle);

        $sourceCategory = self::inferSourceCategory($resumeText, $targetJobTitle);
        $isPivot = $sourceCategory !== 'general'
            && $targetCategory !== 'general'
            && $sourceCategory !== $targetCategory;

        return [
            'is_pivot' => $isPivot,
            'source_category' => $sourceCategory,
            'target_category' => $targetCategory,
            'source_label_ar' => AtsScoringService::categoryLabel($sourceCategory),
            'source_label_en' => self::categoryLabelEn($sourceCategory),
            'target_label_ar' => AtsScoringService::categoryLabel($targetCategory),
            'target_label_en' => self::categoryLabelEn($targetCategory),
            'transferable_keywords' => $isPivot
                ? self::transferableKeywords($resumeText, $sourceCategory, $targetCategory)
                : [],
        ];
    }

    public static function categoryLabelEn(string $category): string
    {
        return match ($category) {
            'software' => 'Software & Engineering',
            'data' => 'Data Science & Analytics',
            'ecommerce' => 'E-Commerce',
            'marketing' => 'Marketing',
            'sales' => 'Sales & Business Development',
            'finance' => 'Finance & Accounting',
            'hr' => 'Human Resources',
            'management' => 'Management & Operations',
            'pharmacy' => 'Pharmacy',
            'healthcare' => 'Healthcare & Medical',
            'engineering' => 'Engineering',
            'legal' => 'Legal & Compliance',
            'supply_chain' => 'Supply Chain & Logistics',
            'hospitality' => 'Hospitality, Tourism & Events',
            'administration' => 'Administration & Customer Support',
            'education' => 'Education, Training & Translation',
            'creative' => 'Creative Design & Media',
            default => 'General Profile (Transferable Skills)',
        };
    }

    /**
     * Infer the candidate's current/most-recent role category from the first experience
     * entry (preferred, since candidates often edit their headline to their target role)
     * and fall back to the top headline lines if experience yields 'general'.
     */
    private static function inferSourceCategory(string $resumeText, string $targetJobTitle): string
    {
        $scorer = new AtsScoringService;
        $sections = $scorer->extractSections($resumeText);

        // 1. Inspect the first non-bullet, non-date role lines inside the Experience section.
        $expLines = $sections['experience']['lines'] ?? [];
        $checked = 0;
        foreach ($expLines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || preg_match('/^[\-\•\*\–\—]\s+/u', $trimmed)) {
                continue;
            }
            if (preg_match('/^(?:19|20)\d{2}\s*[-–—]\s*(?:(?:19|20)\d{2}|present|حتى الآن|الآن)$/iu', $trimmed)) {
                continue;
            }

            $category = AtsScoringService::inferCategory($trimmed);
            if ($category !== 'general') {
                return $category;
            }

            $checked++;
            if ($checked >= 3) {
                break;
            }
        }

        // 2. Fall back to the top headline lines (first 4 non-empty lines), skipping contact lines.
        $targetLower = mb_strtolower(trim($targetJobTitle));
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/u', $resumeText) ?: []),
            static fn (string $line): bool => $line !== '',
        ));

        foreach (array_slice($lines, 0, 4) as $line) {
            $clean = trim((string) preg_replace('/^#{1,6}\s+/u', '', $line));
            if ($clean === '' || str_contains($clean, '@') || preg_match('/linkedin\.com|https?:\/\//iu', $clean)) {
                continue;
            }
            if ($targetLower !== '' && mb_strtolower($clean) === $targetLower) {
                continue;
            }

            $category = AtsScoringService::inferCategory($clean);
            if ($category !== 'general') {
                return $category;
            }
        }

        return 'general';
    }

    /**
     * Return up to 6 honest cross-domain transferable keywords grounded in the CV text
     * (prioritizing target-domain keywords already evidenced in the CV, then evidenced
     * general transferable competencies, then cross-domain overlap).
     *
     * @return list<string>
     */
    private static function transferableKeywords(string $resumeText, string $sourceCategory, string $targetCategory): array
    {
        $allKeywords = AtsScoringService::jobKeywords();
        $lowerText = mb_strtolower($resumeText);
        $normalizedText = AtsScoringService::normalizeArabic($lowerText);
        $isArabicDominant = self::isArabicDominant($resumeText);

        $candidates = [];

        // 1. Target-domain keywords already evidenced in the candidate's CV (e.g. degree/internship/certifications)
        foreach ($allKeywords[$targetCategory] ?? [] as $kw) {
            if (self::textContainsKeyword($lowerText, $normalizedText, $kw)) {
                $candidates[] = $kw;
            }
        }

        // 2. Shared keywords between source and target domains (only when evidenced in the CV)
        $overlap = array_values(array_intersect(
            $allKeywords[$sourceCategory] ?? [],
            $allKeywords[$targetCategory] ?? [],
        ));
        foreach ($overlap as $kw) {
            if (self::textContainsKeyword($lowerText, $normalizedText, $kw)) {
                $candidates[] = $kw;
            }
        }

        // 3. Language-matched general transferable keywords evidenced in the CV
        $generalKeywords = array_values(array_filter(
            $allKeywords['general'] ?? [],
            static fn (string $kw): bool => $isArabicDominant
                ? (bool) preg_match('/\p{Arabic}/u', $kw)
                : ! preg_match('/\p{Arabic}/u', $kw),
        ));

        foreach ($generalKeywords as $kw) {
            if (self::textContainsKeyword($lowerText, $normalizedText, $kw)) {
                $candidates[] = $kw;
            }
        }

        // 4. If fewer than 4 transferable keywords were explicitly matched, supplement with
        //    high-signal cross-domain competencies for the user to confirm in the wizard.
        $fallbackBridge = $isArabicDominant
            ? ['تواصل', 'توثيق', 'جودة', 'امتثال', 'تقارير', 'تعاون']
            : ['communication', 'documentation', 'quality', 'compliance', 'reporting', 'collaboration'];

        foreach ($fallbackBridge as $kw) {
            if (count(array_unique($candidates)) >= 6) {
                break;
            }
            $candidates[] = $kw;
        }

        return array_slice(array_values(array_unique($candidates)), 0, 6);
    }

    private static function textContainsKeyword(string $lowerText, string $normalizedText, string $keyword): bool
    {
        $kw = mb_strtolower(trim($keyword));
        if ($kw === '') {
            return false;
        }

        if (preg_match('/(?:\b|^|[\s،:\-\/\\(])'.preg_quote($kw, '/').'(?:\b|$|[\s،:\-\/\\)])/iu', $lowerText)) {
            return true;
        }

        $normalizedKw = AtsScoringService::normalizeArabic($kw);
        if (preg_match('/\p{Arabic}/u', $normalizedKw)) {
            return (bool) preg_match('/(?:^|[\s،:\-])(?:وال|بال|لل|ال|و|ب|ل)?'.preg_quote($normalizedKw, '/').'(?:[\s،:\-]|$)/iu', $normalizedText);
        }

        return false;
    }

    private static function isArabicDominant(string $resumeText): bool
    {
        $body = preg_replace('/https?:\/\/\S+|[\w.+-]+@[\w-]+\.\w+/iu', ' ', $resumeText) ?? $resumeText;
        $arabic = preg_match_all('/\p{Arabic}/u', $body) ?: 0;
        $latin = preg_match_all('/[a-zA-Z]/u', $body) ?: 0;

        return $arabic > $latin;
    }
}
