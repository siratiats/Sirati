<?php

namespace App\Services\CvImprover;

use App\Models\CvAnalysis;
use App\Models\User;
use App\Services\Ats\EnhancementGapsBuilder;
use App\Services\Subscriptions\SubscriptionGate;
use App\Support\ArabicIndicDigits;

/**
 * Produces deterministic, grounded, hallucination-proof improvement suggestions
 * for an uploaded/analyzed CV, with free vs. Premium locking enforced via SubscriptionGate.
 */
final class CvImproverSuggestionService
{
    public function __construct(
        private readonly EnhancementGapsBuilder $gapsBuilder,
        private readonly SubscriptionGate $gate,
    ) {}

    /**
     * Build the full API session payload for a user's CvAnalysis.
     *
     * @return array<string, mixed>
     */
    public function buildSessionPayload(
        CvAnalysis $analysis,
        User $user,
        ?string $languageOverride = null,
        bool $cached = false,
    ): array {
        $language = $this->resolveLanguage($analysis->resume_text, $languageOverride);
        $gaps = $this->gapsBuilder->build($analysis);
        $rawSuggestions = $this->generateRawSuggestions($analysis, $gaps, $language);

        $hasFullAccess = $this->gate->hasFullAccess($user);
        $freeLimit = $this->gate->freeImproverSuggestionsLimit();

        $publicSuggestions = [];
        $unlockedCount = 0;
        $lockedCount = 0;
        $totalGain = 0;

        foreach ($rawSuggestions as $index => $item) {
            $locked = ! $hasFullAccess && $index >= $freeLimit;
            if ($locked) {
                $lockedCount++;
            } else {
                $unlockedCount++;
            }
            $totalGain += $item['estimated_gain'];

            $publicSuggestions[] = [
                'key' => $item['key'],
                'section' => $item['section'],
                'title' => $item['title'],
                'before' => $item['before'],
                'after' => $locked ? null : $item['after'],
                'reason' => $item['reason'],
                'estimated_gain' => $item['estimated_gain'],
                'requires_fact_confirmation' => $item['requires_fact_confirmation'],
                'fact_prompt' => $item['fact_prompt'],
                'locked' => $locked,
            ];
        }

        $baselineScore = max(0, min(100, (int) $analysis->score_total));
        $gapMax = (int) ($gaps['estimated_max_score'] ?? $baselineScore);
        $projectedScore = $baselineScore >= 96
            ? min(100, max($baselineScore, $gapMax))
            : min(98, max($baselineScore, $gapMax, min(96, $baselineScore + $totalGain)));

        return [
            'analysis_id' => $analysis->id,
            'cached' => $cached,
            'language' => $language,
            'target_job_title' => (string) $analysis->target_job_title,
            'original_filename' => $analysis->original_filename,
            'baseline_score' => $baselineScore,
            'baseline_grade' => (string) $analysis->grade,
            'projected_score' => $projectedScore,
            'score_delta' => max(0, $projectedScore - $baselineScore),
            'is_premium' => $hasFullAccess,
            'free_preview_limit' => $freeLimit,
            'unlocked_count' => $unlockedCount,
            'locked_count' => $lockedCount,
            'suggestions' => $publicSuggestions,
            'enhancement_gaps' => $gaps,
            'extracted_contact' => $this->extractContact((string) $analysis->resume_text, (string) $user->name),
        ];
    }

    /**
     * Returns internal suggestion descriptors keyed by `key` including `locked`
     * status and internal apply metadata (never exposed when locked).
     *
     * @return array<string, array<string, mixed>>
     */
    public function resolveSuggestionsForApply(
        CvAnalysis $analysis,
        User $user,
        ?string $languageOverride = null,
    ): array {
        $language = $this->resolveLanguage($analysis->resume_text, $languageOverride);
        $gaps = $this->gapsBuilder->build($analysis);
        $rawSuggestions = $this->generateRawSuggestions($analysis, $gaps, $language);

        $hasFullAccess = $this->gate->hasFullAccess($user);
        $freeLimit = $this->gate->freeImproverSuggestionsLimit();

        $indexed = [];
        foreach ($rawSuggestions as $index => $item) {
            $item['locked'] = ! $hasFullAccess && $index >= $freeLimit;
            $indexed[$item['key']] = $item;
        }

        return $indexed;
    }

    public function resolveLanguage(string $resumeText, ?string $override = null): string
    {
        if ($override === 'ar' || $override === 'en') {
            return $override;
        }

        $arabicLetters = preg_match_all('/\p{Arabic}/u', $resumeText);
        $totalLetters = preg_match_all('/\p{L}/u', $resumeText);

        if ($totalLetters > 0 && ($arabicLetters / $totalLetters) >= 0.30) {
            return 'ar';
        }

        return 'en';
    }

    /**
     * @return array{full_name: string, email: ?string, phone: ?string, linkedin: ?string}
     */
    public function extractContact(string $resumeText, string $fallbackName = '', ?string $language = null): array
    {
        $resolvedLanguage = $language ?? $this->resolveLanguage($resumeText);

        return [
            'full_name' => $this->guessFullName($resumeText, $fallbackName, $resolvedLanguage),
            'email' => $this->firstMatch('/[\w.+-]+@(?:[\w-]+\.)+[a-z]{2,}/iu', $resumeText),
            'phone' => $this->extractPhone($resumeText),
            'linkedin' => $this->firstMatch('/linkedin\.com\/(?:in|pub)\/[^\s|,;)]+/iu', $resumeText),
        ];
    }

    /**
     * Extract content under a matching section heading until the next section heading,
     * preserving single blank lines so multi-entry sections (jobs, degrees) remain split.
     */
    public function extractHeadingSection(string $text, string $headingPattern): ?string
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $anyHeadingPattern = $this->anyHeadingPattern();

        $capturing = false;
        $headingLevel = 0; // 0 = plain-text heading (do not break on markdown subheadings like ## Role)
        $isExperienceSection = false; // role headings (## Senior Engineer) share the section's level
        $captured = [];
        $previousBlank = false;

        foreach ($lines as $rawLine) {
            $trimmed = trim((string) $rawLine);
            $unbolded = trim((string) preg_replace('/^\*\*(.+)\*\*$/u', '$1', $trimmed));

            // Every block whose heading matches $headingPattern contributes (e.g. Technical Skills + Core Skills).
            if ($unbolded !== '' && preg_match($headingPattern, $unbolded)) {
                if ($captured !== [] && ! $previousBlank) {
                    $captured[] = '';
                }
                $capturing = true;
                $headingLevel = preg_match('/^(#{1,3})\s/u', $unbolded, $m) ? strlen($m[1]) : 0;
                $isExperienceSection = (bool) preg_match('/experience|history|الخبر/iu', $unbolded);
                $previousBlank = true;

                continue;
            }

            if (! $capturing) {
                continue;
            }

            if ($trimmed === '') {
                if ($captured !== [] && ! $previousBlank) {
                    $captured[] = '';
                    $previousBlank = true;
                }

                continue;
            }

            if (preg_match($anyHeadingPattern, $unbolded)) {
                $capturing = false;

                continue;
            }
            if (! $isExperienceSection && $headingLevel > 0 && preg_match('/^(#{1,3})\s/u', $unbolded, $m) && strlen($m[1]) <= $headingLevel) {
                $capturing = false;

                continue;
            }

            $captured[] = $trimmed;
            $previousBlank = false;
        }

        $joined = trim(implode("\n", $captured));

        return $joined === '' ? null : $joined;
    }

    /**
     * Parse non-core sections (Projects, Languages, Awards, Courses, Volunteering,
     * or any custom heading) in their original order so Apply preserves them verbatim.
     *
     * @return list<array{heading: string, body: string}>
     */
    public function extractExtraSections(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $anyHeadingPattern = $this->anyHeadingPattern();
        $coreHeadingPattern = '/^(?:#{1,3}\s*)?(?:summary|professional\s+summary|executive\s+summary|objective|career\s+objective|profile|about\s+me|skills|core\s+skills|core\s+competencies|technical\s+skills|experience|work\s+experience|professional\s+experience|work\s+history|career\s+history|employment\s+history|education|academic\s+background|certifications?|licenses?(?:\s*&\s*certifications?)?|الملخص(?:\s+المهني)?|نبذة(?:\s+عن[ي])?|المهارات(?:\s+الأساسية|\s+التقنية)?|الكفاءات\s+الأساسية|الخبرات(?:\s+العملية|\s+المهنية|\s+الوظيفية)?|الخبرة\s+المهنية|التعليم|المؤهلات(?:\s+العلمية)?|الشهادات(?:\s+والدورات)?|الدورات\s+والشهادات)\s*:?$/iu';

        $sections = [];
        $currentHeading = null;
        $currentIsCore = true;
        $currentLevel = 0;
        $buffer = [];
        $previousBlank = false;

        $flush = static function () use (&$sections, &$currentHeading, &$currentIsCore, &$buffer): void {
            if ($currentHeading !== null && ! $currentIsCore) {
                $body = trim(implode("\n", $buffer));
                if ($body !== '') {
                    $sections[] = [
                        'heading' => $currentHeading,
                        'body' => $body,
                    ];
                }
            }
            $currentHeading = null;
            $currentIsCore = true;
            $buffer = [];
        };

        foreach ($lines as $rawLine) {
            $trimmed = trim((string) $rawLine);
            $unbolded = trim((string) preg_replace('/^\*\*(.+)\*\*$/u', '$1', $trimmed));

            if ($unbolded !== '' && preg_match($anyHeadingPattern, $unbolded)) {
                $flush();
                $currentHeading = trim((string) preg_replace('/^#{1,3}\s*/u', '', rtrim($unbolded, ':')));
                $currentIsCore = (bool) preg_match($coreHeadingPattern, $unbolded);
                $currentLevel = preg_match('/^(#{1,3})\s/u', $unbolded, $m) ? strlen($m[1]) : 0;
                $previousBlank = false;

                continue;
            }

            if ($currentHeading !== null && $currentLevel > 0 && preg_match('/^(#{1,3})\s/u', $unbolded, $m) && strlen($m[1]) <= $currentLevel) {
                $flush();
                $currentHeading = trim((string) preg_replace('/^#{1,3}\s*/u', '', rtrim($unbolded, ':')));
                $currentIsCore = (bool) preg_match($coreHeadingPattern, $unbolded);
                $currentLevel = strlen($m[1]);
                $previousBlank = false;

                continue;
            }

            if ($currentHeading !== null && ! $currentIsCore) {
                if ($trimmed === '') {
                    if ($buffer !== [] && ! $previousBlank) {
                        $buffer[] = '';
                        $previousBlank = true;
                    }
                } else {
                    $buffer[] = $trimmed;
                    $previousBlank = false;
                }
            }
        }

        $flush();

        return $sections;
    }

    private function anyHeadingPattern(): string
    {
        return '/^(?:#{1,3}\s*)?(?:summary|professional\s+summary|executive\s+summary|objective|career\s+objective|profile|about\s+me|skills|core\s+skills|core\s+competencies|technical\s+skills|experience|work\s+experience|professional\s+experience|work\s+history|career\s+history|employment\s+history|education|academic\s+background|certifications?|licenses?(?:\s*&\s*certifications?)?|projects?|key\s+projects?|languages?|awards?|honors?(?:\s*&\s*awards?)?|courses?|training|volunteering|volunteer\s+experience|publications?|references?|الملخص(?:\s+المهني)?|نبذة(?:\s+عن[ي])?|المهارات(?:\s+الأساسية|\s+التقنية)?|الكفاءات\s+الأساسية|الخبرات(?:\s+العملية|\s+المهنية|\s+الوظيفية)?|الخبرة\s+المهنية|التعليم|المؤهلات(?:\s+العلمية)?|الشهادات(?:\s+والدورات)?|الدورات\s+والشهادات|المشاريع(?:\s+البارزة)?|اللغات|الجوائز(?:\s+والتكريمات)?|الدورات(?:\s+التدريبية)?|التطوير\s+المهني|العمل\s+التطوعي)\s*:?$/iu';
    }

    /**
     * @param  array<string, mixed>  $gaps
     * @return list<array<string, mixed>>
     */
    private function generateRawSuggestions(CvAnalysis $analysis, array $gaps, string $language): array
    {
        $isAr = $language === 'ar';
        $resumeText = (string) $analysis->resume_text;
        $targetJobTitle = trim((string) $analysis->target_job_title);
        $keywordsFound = $this->cleanList($analysis->keywords_found ?? []);
        $keywordsMissing = $this->cleanList($analysis->keywords_missing ?? []);

        $suggestions = [];

        // 1. Summary strengthening (grounded strictly in existing CV facts)
        $existingSummary = $this->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:summary|professional\s+summary|executive\s+summary|objective|career\s+objective|profile|about\s+me|الملخص(?:\s+المهني)?|نبذة(?:\s+عن[ي])?)\s*:?$/iu',
        );
        $aiRewrittenSummary = is_array($analysis->ai_feedback) && is_string($analysis->ai_feedback['rewritten_summary'] ?? null)
            ? trim((string) $analysis->ai_feedback['rewritten_summary'])
            : '';

        $improvedSummary = $aiRewrittenSummary !== ''
            ? $aiRewrittenSummary
            : $this->buildGroundedSummary($targetJobTitle, $keywordsFound, $existingSummary, $isAr);

        $suggestions[] = [
            'key' => 'summary_strengthen',
            'section' => 'summary',
            'title' => $isAr ? 'تعزيز الملخص المهني ليتوافق مع ATS' : 'Strengthen Professional Summary for ATS',
            'before' => $existingSummary,
            'after' => $improvedSummary,
            'reason' => $isAr
                ? 'ملخص مهني مركّز يبرز المسمى الوظيفي المستهدف وأقوى مهاراتك المثبتة في السيرة.'
                : 'A focused summary aligning your target role and verified skills boosts ATS relevance immediately.',
            'estimated_gain' => 6,
            'requires_fact_confirmation' => false,
            'fact_prompt' => null,
            'meta' => [],
        ];

        // 2. ATS-friendly headings & clean structure normalization
        $suggestions[] = [
            'key' => 'structure_ats_headings',
            'section' => 'structure',
            'title' => $isAr ? 'توحيد عناوين الأقسام وفق معايير ATS' : 'Standardize Section Headings for ATS Parsers',
            'before' => $isAr
                ? 'تنسيق نصي حر من الملف المرفوع'
                : 'Unstandardized section headings from uploaded file',
            'after' => $isAr
                ? 'الملخص المهني • المهارات الأساسية • الخبرات العملية • التعليم'
                : 'Professional Summary • Core Skills • Experience • Education',
            'reason' => $isAr
                ? 'استخدام عناوين قياسية واضحة يضمن قراءة أنظمة الفرز الآلي لكل أقسام سيرتك دون فقدان بيانات.'
                : 'Standardized headings ensure ATS parsers accurately index your experience, skills, and education.',
            'estimated_gain' => 5,
            'requires_fact_confirmation' => false,
            'fact_prompt' => null,
            'meta' => [],
        ];

        // 3. Experience action-verb rewrites (up to 2 real bullets from the uploaded CV)
        $experienceBullets = $this->extractExperienceBullets($resumeText, 4);
        $verbCount = 0;
        foreach ($experienceBullets as $bullet) {
            if ($verbCount >= 2) {
                break;
            }
            $rewritten = $this->strengthenBulletActionVerb($bullet, $isAr);
            if ($rewritten === $bullet) {
                continue;
            }
            $verbCount++;
            $suggestions[] = [
                'key' => "exp_action_verb_{$verbCount}",
                'section' => 'experience',
                'title' => $isAr
                    ? "تقوية صياغة إنجاز الخبرة ({$verbCount}) بأفعال قيادية"
                    : "Strengthen Experience Bullet ({$verbCount}) with Action Verbs",
                'before' => $bullet,
                'after' => $rewritten,
                'reason' => $isAr
                    ? 'بدء نقاط الخبرة بأفعال إنجاز قوية يرفع تأثير سيرتك لدى مسؤولي التوظيف دون تغيير الحقائق.'
                    : 'Leading experience bullets with strong action verbs improves recruiter scan impact without altering facts.',
                'estimated_gain' => 4,
                'requires_fact_confirmation' => false,
                'fact_prompt' => null,
                'meta' => ['original_bullet' => $bullet],
            ];
        }

        // 4. Clean ATS Skills formatting (grounded in existing skills)
        $existingSkillsBlock = $this->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:skills|core\s+skills|core\s+competencies|technical\s+skills|المهارات(?:\s+الأساسية|\s+التقنية)?|الكفاءات\s+الأساسية)\s*:?$/iu',
        );
        if ($keywordsFound !== [] || $existingSkillsBlock !== null) {
            $normalizedSkills = $keywordsFound !== []
                ? implode(', ', array_slice($keywordsFound, 0, 12))
                : (string) preg_replace('/\s*[\n•▪|]+\s*/u', ', ', trim((string) $existingSkillsBlock));

            $suggestions[] = [
                'key' => 'skills_organize_ats',
                'section' => 'skills',
                'title' => $isAr ? 'تنظيم قسم المهارات بصيغة قابلة للفرز' : 'Format Skills Section for Clean ATS Parsing',
                'before' => $existingSkillsBlock,
                'after' => $normalizedSkills,
                'reason' => $isAr
                    ? 'عرض المهارات بقائمة واضحة ومنظمة يسهل مطابقتها مع متطلبات الوظيفة.'
                    : 'Listing skills in a clean, scannable format improves keyword extraction accuracy.',
                'estimated_gain' => 4,
                'requires_fact_confirmation' => false,
                'fact_prompt' => null,
                'meta' => ['skills' => $keywordsFound],
            ];
        }

        // 5. Missing ATS keywords (requires explicit user fact confirmation — anti-hallucination!)
        if ($keywordsMissing !== []) {
            $topMissing = array_slice($keywordsMissing, 0, 6);
            $suggestions[] = [
                'key' => 'skills_add_missing',
                'section' => 'skills',
                'title' => $isAr ? 'إضافة مهارات مطلوبة غير مذكورة في سيرتك' : 'Add Missing High-Impact Role Keywords',
                'before' => $keywordsFound !== [] ? implode(', ', array_slice($keywordsFound, 0, 6)) : null,
                'after' => implode(', ', $topMissing),
                'reason' => $isAr
                    ? 'هذه المهارات مطلوبة بكثرة لهذا المسمى الوظيفي. أضفها فقط إذا كنت تتقنها فعلياً.'
                    : 'These keywords are frequently required for this role. Add them only if you genuinely have them.',
                'estimated_gain' => min(10, max(4, count($topMissing) * 2)),
                'requires_fact_confirmation' => true,
                'fact_prompt' => $isAr
                    ? 'أؤكد أنني أمتلك هذه المهارات ومارستها فعلياً.'
                    : 'I confirm I genuinely have hands-on experience with these skills.',
                'meta' => ['missing_keywords' => $topMissing],
            ];
        }

        // 6. Quantified metrics gap (from EnhancementGapsBuilder — requires fact confirmation)
        foreach ($gaps['gaps'] ?? [] as $gap) {
            $gapType = (string) ($gap['type'] ?? '');
            $gapId = (string) ($gap['id'] ?? '');

            if ($gapType === 'metric_bullet' && $gapId === 'metric_bullet_1') {
                $contextBullet = is_string($gap['context'] ?? null) ? trim((string) $gap['context']) : null;
                $suggestions[] = [
                    'key' => 'exp_quantify_1',
                    'section' => 'experience',
                    'title' => $isAr ? 'إضافة أرقام ونتائج قابلة للقياس للخبرة' : 'Quantify Key Experience Achievement',
                    'before' => $contextBullet,
                    'after' => $contextBullet !== null
                        ? ($isAr
                            ? $contextBullet.' (مع توثيق النسبة أو العدد الفعلي للإنجاز)'
                            : $contextBullet.' (with verified measurable outcome)')
                        : ($isAr
                            ? 'تضمين أرقام حقيقية (نسبة تحسين، عدد عملاء، أو حجم مشاريع) في إنجازات الخبرة.'
                            : 'Include real metrics (%, volume, or scale) in your key experience bullets.'),
                    'reason' => $isAr
                        ? 'السير الذاتية التي تحتوي على أرقام ونتائج ملموسة تحقق درجات ATS أعلى بشكل ملحوظ.'
                        : 'Resumes with concrete numbers and measurable outcomes score significantly higher in ATS screening.',
                    'estimated_gain' => (int) ($gap['estimated_points'] ?? 4),
                    'requires_fact_confirmation' => true,
                    'fact_prompt' => $isAr
                        ? 'أؤكد أن الأرقام أو النتائج المضافة حقيقية وتعكس إنجازي الفعلي.'
                        : 'I confirm any added metrics accurately reflect my real work.',
                    'meta' => ['gap_id' => $gapId, 'original_bullet' => $contextBullet],
                ];
            } elseif ($gapType === 'missing_dates') {
                $roleContext = is_string($gap['context'] ?? null) ? trim((string) $gap['context']) : null;
                $suggestions[] = [
                    'key' => 'experience_add_dates',
                    'section' => 'experience',
                    'title' => $isAr ? 'إضافة تواريخ الخبرات العملية' : 'Add Employment Dates to Experience',
                    'before' => $roleContext,
                    'after' => $isAr
                        ? 'إضافة الفترة الزمنية الدقيقة لكل خبرة (مثال: 2021 – حتى الآن)'
                        : 'Add accurate date ranges to each role (e.g., 2021 – Present)',
                    'reason' => $isAr
                        ? 'أنظمة ATS تعتمد على التواريخ لحساب سنوات الخبرة بدقة.'
                        : 'ATS parsers rely on clear date ranges to calculate your years of experience.',
                    'estimated_gain' => (int) ($gap['estimated_points'] ?? 4),
                    'requires_fact_confirmation' => true,
                    'fact_prompt' => $isAr
                        ? 'أؤكد صحة تواريخ الخبرات العملية المضافة.'
                        : 'I confirm the employment dates provided are accurate.',
                    'meta' => ['gap_id' => $gapId],
                ];
            } elseif ($gapType === 'contact_linkedin') {
                $suggestions[] = [
                    'key' => 'contact_add_linkedin',
                    'section' => 'contact',
                    'title' => $isAr ? 'إضافة رابط حساب لينكدإن في الترويسة' : 'Add LinkedIn Profile to Contact Header',
                    'before' => null,
                    'after' => 'linkedin.com/in/your-profile',
                    'reason' => $isAr
                        ? 'إضافة رابط لينكدإن الموثق يرفع اكتمال بيانات التواصل وثقة مسؤولي التوظيف.'
                        : 'Including a verified LinkedIn profile improves contact completeness and recruiter trust.',
                    'estimated_gain' => (int) ($gap['estimated_points'] ?? 2),
                    'requires_fact_confirmation' => true,
                    'fact_prompt' => $isAr
                        ? 'أؤكد أنني أملك حساب لينكدإن نشطاً لإضافته.'
                        : 'I confirm I have an active LinkedIn profile to include.',
                    'meta' => ['gap_id' => $gapId],
                ];
            }
        }

        return $suggestions;
    }

    /**
     * @param  list<string>  $keywordsFound
     */
    private function buildGroundedSummary(string $targetJobTitle, array $keywordsFound, ?string $existingSummary, bool $isAr): string
    {
        $topSkills = array_slice($keywordsFound, 0, 5);
        $skillsPhrase = implode($isAr ? '، ' : ', ', $topSkills);

        if ($isAr) {
            $role = $targetJobTitle !== '' ? $targetJobTitle : 'محترف متخصص';
            if ($skillsPhrase !== '') {
                return "{$role} يتمتع بخبرة عملية موثقة في {$skillsPhrase}، مع تركيز على تقديم نتائج واضحة وجودة تنفيذ عالية تدعم أهداف فريق العمل.";
            }

            if ($existingSummary !== null && mb_strlen($existingSummary) >= 20) {
                return "{$role} — ".trim(preg_replace('/\s+/u', ' ', $existingSummary) ?? $existingSummary);
            }

            return "{$role} بخبرة عملية في تنفيذ المهام والمشاريع باحترافية عالية والتركيز على تحسين الأداء وتحقيق نتائج قابلة للقياس.";
        }

        $role = $targetJobTitle !== '' ? $targetJobTitle : 'Results-oriented Professional';
        if ($skillsPhrase !== '') {
            return "{$role} with proven hands-on experience in {$skillsPhrase}, focused on delivering reliable outcomes and measurable value across team initiatives.";
        }

        if ($existingSummary !== null && mb_strlen($existingSummary) >= 20) {
            return "{$role} — ".trim(preg_replace('/\s+/u', ' ', $existingSummary) ?? $existingSummary);
        }

        return "{$role} with practical experience delivering high-quality work, collaborating effectively, and driving measurable operational improvements.";
    }

    /**
     * @return list<string>
     */
    private function extractExperienceBullets(string $resumeText, int $limit): array
    {
        $experienceBlock = $this->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:professional\s+experience|work\s+experience|experience|work\s+history|career\s+history|employment\s+history|الخبرات\s+العملية|الخبرة\s+المهنية|الخبرات\s+المهنية|الخبرات)\s*:?$/iu',
        );

        $source = $experienceBlock ?? $resumeText;
        $lines = preg_split('/\R/u', $source) ?: [];
        $bullets = [];

        foreach ($lines as $rawLine) {
            $line = trim((string) $rawLine);
            if ($line === '' || preg_match('/^#{1,3}\s/u', $line)) {
                continue;
            }
            $isBullet = (bool) preg_match('/^[-•*▪–—]\s+/u', $line);
            if (! $isBullet) {
                continue;
            }
            $clean = trim((string) preg_replace('/^[-•*▪–—]\s+/u', '', $line));
            if (mb_strlen($clean) < 15 || mb_strlen($clean) > 260) {
                continue;
            }
            if (str_contains($clean, '@') || str_contains($clean, 'linkedin.com')) {
                continue;
            }
            $bullets[] = $clean;
            if (count($bullets) >= $limit) {
                break;
            }
        }

        return $bullets;
    }

    private function strengthenBulletActionVerb(string $bullet, bool $isAr): string
    {
        $trimmed = trim($bullet);
        if ($trimmed === '') {
            return $trimmed;
        }

        if ($isAr) {
            if (preg_match('/^(?:نفّ?ذت|قدت|توليت|صممت|طوّ?رت|رفعت|حسّ?نت|حققت|أنشأت|أطلقت|أشرفت|ابتكرت|أنجزت|أعدت|ساهمت)\b/iu', $trimmed)) {
                return $trimmed;
            }

            $replacements = [
                '/^(?:مسؤول\s+عن|كنت\s+مسؤولاً?\s+عن|العمل\s+على|المساعدة\s+في|القيام\s+بـ?)\s+/iu' => 'توليت تنفيذ ',
                '/^(?:إدارة|تنظيم)\s+/iu' => 'قدت إدارة وتنظيم ',
                '/^(?:تطوير|بناء)\s+/iu' => 'صممت وطوّرت ',
                '/^(?:تحسين)\s+/iu' => 'رفعت كفاءة ',
            ];

            foreach ($replacements as $pattern => $replacement) {
                $updated = preg_replace($pattern, $replacement, $trimmed, 1);
                if (is_string($updated) && $updated !== $trimmed) {
                    return $updated;
                }
            }

            return 'نفّذت بكفاءة: '.$trimmed;
        }

        if (preg_match('/^(?:spearheaded|delivered|led|engineered|optimized|architected|designed|launched|increased|reduced|automated|directed|orchestrated|implemented|scaled|established|drove|accelerated|streamlined|pioneered)\b/i', $trimmed)) {
            return $trimmed;
        }

        $replacements = [
            '/^(?:responsible\s+for|duties\s+included|tasked\s+with|worked\s+on|helped\s+with|assisted\s+with)\s+/i' => 'Delivered ',
            '/^(?:managed|handled)\s+/i' => 'Led and streamlined ',
            '/^(?:developed|built|created|made)\s+/i' => 'Engineered and delivered ',
            '/^(?:improved|updated)\s+/i' => 'Optimized ',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $updated = preg_replace($pattern, $replacement, $trimmed, 1);
            if (is_string($updated) && $updated !== $trimmed) {
                return $updated;
            }
        }

        return 'Spearheaded: '.$trimmed;
    }

    /**
     * @param  array<mixed>  $items
     * @return list<string>
     */
    private function cleanList(array $items): array
    {
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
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

    private function guessFullName(string $resumeText, string $accountName = '', string $language = 'ar'): string
    {
        $checked = 0;
        foreach (preg_split('/\R/u', $resumeText) ?: [] as $raw) {
            $line = trim((string) $raw);
            if ($line === '') {
                continue;
            }
            $checked++;
            $isHeading = (bool) preg_match('/^#{2,}\s/u', $line);
            $name = trim((string) preg_replace('/^#\s+/u', '', $line));
            $digitCount = strlen(preg_replace('/\D/', '', ArabicIndicDigits::normalize($name)) ?? '');
            if (
                ! $isHeading
                && $name !== ''
                && mb_strlen($name) <= 160
                && ! str_contains($name, '@')
                && ! preg_match('/(?:https?:\/\/|www\.|linkedin\.com)/iu', $name)
                && $digitCount < 7
            ) {
                return $name;
            }
            if ($checked >= 5) {
                break;
            }
        }

        if (trim($accountName) !== '') {
            return trim($accountName);
        }

        return $language === 'en' ? 'CV Owner' : 'صاحب السيرة';
    }

    private function firstMatch(string $pattern, string $text): ?string
    {
        preg_match($pattern, $text, $matches);

        return $matches[0] ?? null;
    }

    private function extractPhone(string $text): ?string
    {
        $normalized = ArabicIndicDigits::normalize($text);
        $cleaned = preg_replace([
            '/(?<!\d)(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])[.\/-](?:0?[1-9]|[12]\d|3[01])(?!\d)/u',
            '/(?<!\d)(?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}[ \t]*[-–—\/][ \t]*(?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}[ \t]*[-–—\/][ \t]*(?:19|20)\d{2}(?!\d)/u',
        ], ' ', $normalized) ?? $normalized;

        if (! preg_match_all('/(?<!\d)(\+?(?:\(\d{2,4}\)|\d)[\d \t\-().]{6,18}\d)(?!\d)/u', $cleaned, $matches)) {
            return null;
        }

        foreach ($matches[1] as $candidate) {
            $digits = preg_replace('/\D/', '', $candidate) ?? '';
            $digitCount = strlen($digits);
            if ($digitCount >= 9 && $digitCount <= 15) {
                return trim($candidate);
            }
        }

        return null;
    }
}
