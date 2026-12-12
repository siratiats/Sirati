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

        $normalizedSource = ArabicIndicDigits::normalize($sourceText);
        // Strip phone numbers and standalone 4-digit years so dates/phones are not treated as metrics.
        $cleaned = preg_replace('/\+?\d[\d \t\-().]{7,}\d/u', ' ', $normalizedSource) ?? $normalizedSource;
        $cleaned = preg_replace('/\b(?:19|20)\d{2}\b/u', ' ', $cleaned) ?? $cleaned;

        preg_match_all(
            '/(?:\d+(?:,\d+)*(?:\.\d+)?\s*[%٪]|\$\s*\d+(?:,\d+)*(?:\.\d+)?(?:\s*[kKmMbB]\b)?|\b\d+(?:,\d+)*(?:\.\d+)?\+(?!\d)|\b\d+(?:,\d+)*(?:\.\d+)?\s*(?:SAR|USD|AED|EUR|K|M|B|x|X|ريال|دولار|ألف|مليون|مستخدم|مستخدمين|عميل|عملاء|مشروع|مشاريع|موظف|موظفين|فريق|ساعة|ساعات|يوم|أيام|أسبوع|شهر|أشهر|سنوات|سنة|users?|clients?|customers?|projects?|teams?|members?|engineers?|hours?|days?|weeks?|months?|years?)\b)/iu',
            $cleaned,
            $matches,
        );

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
                    if (! str_contains($normalizedMarkdown, $year)) {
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
                '/(?:\$\s*)?\d+(?:,\d+)*(?:\.\d+)?(?:\s*[%٪]|\s*[kKmMbB]\b)?/u',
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
            if (! str_contains($normalizedMarkdown, $this->normalizeForSearch($kw))) {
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

    private function stripNumberFormatting(string $normalizedText): string
    {
        return preg_replace('/(?<=\d),(?=\d)/u', '', $normalizedText) ?? $normalizedText;
    }

    private function extractNumericCore(string $token): ?string
    {
        if (! preg_match('/\d+(?:,\d+)*(?:\.\d+)?/u', $token, $m)) {
            return null;
        }

        return str_replace(',', '', $m[0]);
    }

    private function numericTokenSignature(string $rawToken, string $numberCore): string
    {
        if (str_contains($rawToken, '%') || str_contains($rawToken, '٪')) {
            return '%:'.$numberCore;
        }

        if (str_contains($rawToken, '$')) {
            $scale = '';
            if (preg_match('/\$\s*\d+(?:,\d+)*(?:\.\d+)?\s*([kmb])\b/iu', $rawToken, $m)) {
                $scale = strtolower($m[1]);
            }

            return '$:'.$numberCore.$scale;
        }

        return 'n:'.$numberCore;
    }

    private function containsNumericToken(string $rawToken, string $numberCore, string $normalizedMarkdown, string $compactMarkdown): bool
    {
        $isPercent = str_contains($rawToken, '%') || str_contains($rawToken, '٪');
        $quoted = preg_quote($numberCore, '/');

        if ($isPercent) {
            return (bool) preg_match('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)\s*%/u', $compactMarkdown);
        }

        if (str_contains($rawToken, '$')) {
            if (preg_match('/\$\s*\d+(?:,\d+)*(?:\.\d+)?\s*([kmb])\b/iu', $rawToken, $scaleMatch)) {
                $scale = strtolower($scaleMatch[1]);

                return (bool) preg_match('/\$\s*'.$quoted.'(?!\d)(?!\.\d)\s*'.$scale.'\b/iu', $compactMarkdown);
            }

            return (bool) preg_match('/\$\s*'.$quoted.'(?!\d)(?!\.\d)(?!\s*[kmb]\b)/iu', $compactMarkdown);
        }

        return (bool) preg_match('/(?<!\d\.)(?<!\d)'.$quoted.'(?!\d)(?!\.\d)/u', $compactMarkdown)
            || str_contains($normalizedMarkdown, $this->normalizeForSearch($rawToken));
    }
}
