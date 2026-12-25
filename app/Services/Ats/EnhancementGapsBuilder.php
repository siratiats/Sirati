<?php

namespace App\Services\Ats;

use App\Models\CvAnalysis;
use App\Support\ArabicIndicDigits;
use App\Support\CvSourceText;

/**
 * Computes up to 5 high-impact, user-fillable ATS gaps from an existing CvAnalysis
 * so the Enhancement Gaps wizard asks only for facts actually missing from the CV.
 */
final class EnhancementGapsBuilder
{
    public const MAX_GAPS = 5;

    public const MAX_KEYWORD_OPTIONS = 8;

    public const MAX_METRIC_BULLETS = 2;

    /**
     * Units / nouns that make a bare number a metric (regex alternation, case-insensitive).
     */
    private const METRIC_WORD_UNITS = 'SAR|USD|AED|EUR|ريال|دولار|ألف|مليون|مستخدم(?:اً|ًا|ا)?|مستخدمين|عميل(?:اً|ًا|ا)?|عملاء|مشروع(?:اً|ًا|ا)?|مشاريع|موظف(?:اً|ًا|ا)?|موظفين|فريق|ساعة|يوم|أسبوع|شهر|سن(?:ة|وات)|users?|clients?|customers?|patients?|projects?|teams?|members?|engineers?|hours?|days?|weeks?|months?|years?';

    /** Single-letter magnitude suffixes are valid after a metric number but too ambiguous after a bare year. */
    private const METRIC_UNITS = 'K|M|B|x|X|'.self::METRIC_WORD_UNITS;

    /**
     * @return array{
     *     analysis_id: int,
     *     current_score: int,
     *     estimated_max_score: int,
     *     skip_ceiling_score: int,
     *     gaps: list<array{
     *         id: string,
     *         type: string,
     *         title_ar: string,
     *         title_en: string,
     *         hint_ar: string,
     *         hint_en: string,
     *         estimated_points: int,
     *         required: bool,
     *         context: string|null,
     *         options: list<string>
     *     }>
     * }
     */
    public function build(CvAnalysis $analysis): array
    {
        $resumeText = (string) $analysis->resume_text;
        $normalizedText = ArabicIndicDigits::normalize($resumeText);
        $currentScore = max(0, min(100, (int) $analysis->score_total));
        $pivot = CareerPivotDetector::detect($resumeText, (string) $analysis->target_job_title);

        $candidates = [];

        // 0. Career-pivot transferable skills confirmation (when pivot detected)
        if (($pivot['is_pivot'] ?? false) === true) {
            $sourceEn = (string) ($pivot['source_label_en'] ?? $pivot['source_category'] ?? '');
            $targetEn = (string) ($pivot['target_label_en'] ?? $pivot['target_category'] ?? '');
            $sourceAr = (string) ($pivot['source_label_ar'] ?? $sourceEn);
            $targetAr = (string) ($pivot['target_label_ar'] ?? $targetEn);

            $candidates[] = [
                'priority' => 0,
                'gap' => [
                    'id' => 'career_pivot.confirm',
                    'type' => 'career_pivot_confirm',
                    'title_ar' => 'تأكيد المهارات القابلة للانتقال بين المجالين',
                    'title_en' => 'Confirm transferable skills for your career pivot',
                    'hint_ar' => "اختر المهارات التي مارستها فعلياً لربط خبرتك في {$sourceAr} بدور {$targetAr} بصدق.",
                    'hint_en' => "Select skills you truly have to bridge your {$sourceEn} background to {$targetEn}.",
                    'estimated_points' => 5,
                    'required' => false,
                    'context' => "{$sourceEn} -> {$targetEn}",
                    'options' => array_values(array_filter(array_map(
                        static fn (mixed $kw): string => is_scalar($kw) ? trim((string) $kw) : '',
                        is_array($pivot['transferable_keywords'] ?? null) ? $pivot['transferable_keywords'] : [],
                    ))),
                ],
            ];
        }

        // 1. Missing keywords confirmation (highest impact when keywords_missing is non-empty)
        $missingKeywords = $this->cleanKeywords($analysis->keywords_missing ?? []);
        if ($missingKeywords !== []) {
            $options = array_slice($missingKeywords, 0, self::MAX_KEYWORD_OPTIONS);
            $candidates[] = [
                'priority' => 1,
                'gap' => [
                    'id' => 'keywords_confirm',
                    'type' => 'keywords_confirm',
                    'title_ar' => 'أكد المهارات التي تتقنها فعلياً',
                    'title_en' => 'Confirm skills you genuinely have',
                    'hint_ar' => 'اختر فقط المهارات التي مارستها فعلاً ليتم دمجها بصدق في سيرتك.',
                    'hint_en' => 'Select only skills you truly have so we weave them truthfully into your CV.',
                    'estimated_points' => min(14, max(4, count($options) * 2)),
                    'required' => false,
                    'context' => trim((string) $analysis->target_job_title) !== '' ? trim((string) $analysis->target_job_title) : null,
                    'options' => $options,
                ],
            ];
        }

        // 2. Quantified experience bullets (up to 2 real bullets when quantifiedCount < 3)
        $quantifiedCount = $this->countQuantifiedMetrics($normalizedText);
        if ($quantifiedCount < 3) {
            $needed = min(self::MAX_METRIC_BULLETS, 3 - $quantifiedCount);
            $bullets = $this->extractUnquantifiedExperienceBullets($resumeText, $needed);

            if ($bullets === []) {
                $candidates[] = [
                    'priority' => 2,
                    'gap' => [
                        'id' => 'metric_bullet_1',
                        'type' => 'metric_bullet',
                        'title_ar' => 'أضف رقماً أو نتيجة قياسية لإنجاز رئيسي',
                        'title_en' => 'Add a measurable outcome to a key achievement',
                        'hint_ar' => 'مثال: خفضت التكاليف 20%، أو قدت فريقاً من 6 أشخاص، أو خدمت 150 عميلاً شهرياً.',
                        'hint_en' => 'Example: reduced costs by 20%, led a team of 6, or served 150 clients/month.',
                        'estimated_points' => 4,
                        'required' => false,
                        'context' => null,
                        'options' => [],
                    ],
                ];
            } else {
                foreach ($bullets as $idx => $bullet) {
                    $n = $idx + 1;
                    $candidates[] = [
                        'priority' => 2,
                        'gap' => [
                            'id' => "metric_bullet_{$n}",
                            'type' => 'metric_bullet',
                            'title_ar' => "أضف نتيجة رقمية لهذا الإنجاز ({$n})",
                            'title_en' => "Add a real number to this bullet ({$n})",
                            'hint_ar' => 'أضف نسبة مئوية أو عدداً حقيقياً (مثل: 30%، 50 مستخدماً، 12 مشروعاً).',
                            'hint_en' => 'Add a real percentage, volume, or count (e.g., 30%, 50 users, 12 projects).',
                            'estimated_points' => 4,
                            'required' => false,
                            'context' => $bullet,
                            'options' => [],
                        ],
                    ];
                }
            }
        }

        // 3. Missing experience dates
        if ($this->isMissingExperienceDates($normalizedText)) {
            $roleContext = $this->extractFirstExperienceRoleLine($resumeText);
            $candidates[] = [
                'priority' => 3,
                'gap' => [
                    'id' => 'missing_dates',
                    'type' => 'missing_dates',
                    'title_ar' => 'أضف تواريخ الخبرة العملية',
                    'title_en' => 'Add employment dates',
                    'hint_ar' => 'مثال: 2021 – حتى الآن أو 2019 – 2023 لتوضيح مدة خبرتك لأنظمة ATS.',
                    'hint_en' => 'Example: 2021 – Present or 2019 – 2023 so ATS parsers verify tenure.',
                    'estimated_points' => 4,
                    'required' => false,
                    'context' => $roleContext,
                    'options' => [],
                ],
            ];
        }

        // 4. Missing LinkedIn profile
        if (! $this->hasLinkedIn($normalizedText)) {
            $candidates[] = [
                'priority' => 4,
                'gap' => [
                    'id' => 'contact_linkedin',
                    'type' => 'contact_linkedin',
                    'title_ar' => 'أضف رابط حساب لينكدإن',
                    'title_en' => 'Add your LinkedIn profile URL',
                    'hint_ar' => 'مثال: linkedin.com/in/your-name',
                    'hint_en' => 'Example: linkedin.com/in/your-name',
                    'estimated_points' => 2,
                    'required' => false,
                    'context' => null,
                    'options' => [],
                ],
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            $pointsCmp = $b['gap']['estimated_points'] <=> $a['gap']['estimated_points'];
            if ($pointsCmp !== 0) {
                return $pointsCmp;
            }

            return $a['priority'] <=> $b['priority'];
        });

        $gaps = array_values(array_map(
            static fn (array $entry): array => $entry['gap'],
            array_slice($candidates, 0, self::MAX_GAPS),
        ));

        $gapPointsTotal = array_sum(array_column($gaps, 'estimated_points'));
        $structuralLift = $currentScore >= 85
            ? min(3, 100 - $currentScore)
            : max(4, min(12, (int) round((100 - $currentScore) * 0.25)));

        $skipCeilingScore = min(100, $currentScore + $structuralLift);
        $rawMax = $currentScore + $gapPointsTotal + ($gaps === [] ? 0 : 4);
        $estimatedMaxScore = $currentScore >= 96
            ? min(100, max($skipCeilingScore, $rawMax))
            : min(96, max($skipCeilingScore, $rawMax));

        return [
            'analysis_id' => $analysis->id,
            'current_score' => $currentScore,
            'estimated_max_score' => $estimatedMaxScore,
            'skip_ceiling_score' => min($skipCeilingScore, $estimatedMaxScore),
            'career_pivot' => $pivot,
            'gaps' => $gaps,
        ];
    }

    /**
     * @param  array<mixed>  $keywords
     * @return list<string>
     */
    private function cleanKeywords(array $keywords): array
    {
        $seen = [];
        $result = [];

        foreach ($keywords as $keyword) {
            if (! is_scalar($keyword)) {
                continue;
            }
            $trimmed = trim((string) $keyword);
            if ($trimmed === '') {
                continue;
            }
            $lower = mb_strtolower($trimmed, 'UTF-8');
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $result[] = $trimmed;
        }

        return $result;
    }

    private function hasLinkedIn(string $normalizedText): bool
    {
        // Same rule as AtsScoringService (only /in/ profile URLs count), so the gap list and the
        // score never disagree about a missing LinkedIn link.
        return (bool) preg_match('/\blinkedin\.com\/in\/[^\s|,;)]+/iu', $normalizedText);
    }

    private function isMissingExperienceDates(string $normalizedText): bool
    {
        if (preg_match('/(?<!\d)(?:19|20)\d{2}\s*[-–—]\s*(?:present|current|now|حتى\s+الآن|الآن)(?![\p{L}\p{N}_])/iu', $normalizedText)) {
            return false;
        }

        preg_match_all('/\b(?:19|20)\d{2}\b/u', $normalizedText, $matches);
        $distinctYears = array_unique($matches[0] ?? []);

        return count($distinctYears) < 2;
    }

    private function countQuantifiedMetrics(string $normalizedText): int
    {
        $unitLookahead = '(?!\s*(?:'.self::METRIC_WORD_UNITS.')(?![\p{L}\p{N}_]))';

        // MM/YYYY and YYYY/MM date tokens are never metrics.
        $stripped = preg_replace(
            '/(?<!\d)(?:0?[1-9]|1[0-2])\s*[\/.]\s*(?:19|20)\d{2}(?!\d)|(?<!\d)(?:19|20)\d{2}\s*[\/.]\s*(?:0?[1-9]|1[0-2])(?!\d)/u',
            ' ',
            $normalizedText,
        ) ?? $normalizedText;
        // Years are dates, except a number directly followed by a unit ("2000 clients").
        $stripped = preg_replace('/\b(?:19|20)\d{2}\b'.$unitLookahead.'/iu', '', $stripped) ?? $stripped;
        // Phone-like digit runs are stripped, but never a range or grouped number that ends in a
        // unit ("100 - 150 users", "1 000 000 SAR"); the (?!\d) stops backtracking to a shorter run.
        $stripped = preg_replace(
            '/(?<![\d])\+?\d[\d\s\-().]{7,}\d(?!\d)'.$unitLookahead.'/iu',
            '',
            $stripped,
        ) ?? $stripped;

        preg_match_all(
            '/(?:\d+(?:[.,]\d+)?\s*[%٪]|\$\s*\d[\d,.]*\s*[kKmMbB]?|\b\d[\d,.]*\+(?!\d)|\b\d[\d,.]*\s*(?:'.self::METRIC_UNITS.')(?![\p{L}\p{N}_]))/iu',
            $stripped,
            $matches,
        );

        return count($matches[0] ?? []);
    }

    /**
     * @return list<string>
     */
    private function extractUnquantifiedExperienceBullets(string $resumeText, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $experienceLines = $this->extractExperienceSectionLines($resumeText);
        $sourceLines = $experienceLines !== [] ? $experienceLines : (preg_split('/\R/u', $resumeText) ?: []);
        $bullets = [];

        foreach ($sourceLines as $rawLine) {
            $line = trim((string) $rawLine);
            if ($line === '' || preg_match('/^#{1,3}\s/u', $line)) {
                continue;
            }

            $isBullet = (bool) preg_match('/^[-•*▪–—]\s+/u', $line);
            // Only real bullets: role headers, dates and company lines are not achievements.
            if (! $isBullet) {
                continue;
            }

            $clean = trim((string) preg_replace('/^[-•*▪–—]\s+/u', '', $line));
            if (mb_strlen($clean) < 15 || mb_strlen($clean) > 180) {
                continue;
            }

            // Skip contact lines or role header lines with pipes.
            if (str_contains($clean, '@') || str_contains($clean, 'linkedin.com') || substr_count($clean, '|') >= 2) {
                continue;
            }

            // Skip bullets that already have a quantified metric.
            $normalizedClean = ArabicIndicDigits::normalize($clean);
            if ($this->countQuantifiedMetrics($normalizedClean) > 0) {
                continue;
            }

            $bullets[] = $clean;
            if (count($bullets) >= $limit) {
                break;
            }
        }

        return $bullets;
    }

    private function extractFirstExperienceRoleLine(string $resumeText): ?string
    {
        $experienceLines = $this->extractExperienceSectionLines($resumeText);

        foreach ($experienceLines as $rawLine) {
            $line = trim((string) preg_replace('/^#{1,3}\s+/u', '', trim((string) $rawLine)));
            if ($line === '' || preg_match('/^[-•*▪–—]\s+/u', $line)) {
                continue;
            }
            if (mb_strlen($line) >= 4 && mb_strlen($line) <= 120) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function extractExperienceSectionLines(string $resumeText): array
    {
        $lines = preg_split('/\R/u', $resumeText) ?: [];
        $inExperience = false;
        $headingLevel = 2;
        $captured = [];

        $experienceHeadingPattern = '/^(?:#{1,3}\s*)?(?:professional\s+experience|work\s+experience|experience|employment\s+history|الخبرات\s+العملية|الخبرة\s+المهنية|الخبرات\s+المهنية|الخبرات)\s*:?$/iu';
        $otherHeadingPattern = '/^(?:#{1,3}\s*)?(?:summary|professional\s+summary|objective|skills|core\s+skills|core\s+competencies|education|certifications?|projects?|languages?|awards?|courses?|الملخص(?:\s+المهني)?|المهارات(?:\s+الأساسية)?|الكفاءات\s+الأساسية|التعليم|المؤهلات(?:\s+العلمية)?|الشهادات(?:\s+والدورات)?|المشاريع|اللغات|التطوير\s+المهني)\s*:?$/iu';

        foreach ($lines as $rawLine) {
            $trimmed = CvSourceText::canonicalHeading(trim((string) $rawLine));
            if ($trimmed === '') {
                continue;
            }

            if (! $inExperience && preg_match($experienceHeadingPattern, $trimmed)) {
                $inExperience = true;
                $headingLevel = preg_match('/^(#{1,3})\s/u', $trimmed, $m) ? strlen($m[1]) : 2;

                continue;
            }

            if ($inExperience) {
                if (preg_match($otherHeadingPattern, $trimmed)) {
                    break;
                }
                if (preg_match('/^(#{1,3})\s/u', $trimmed, $m) && strlen($m[1]) <= $headingLevel) {
                    break;
                }

                $captured[] = $trimmed;
            }
        }

        return $captured;
    }
}
