<?php

namespace App\Services;

use App\Cv\CvDocument;
use App\Services\Ats\ScoreInput;
use App\Support\ArabicIndicDigits;

class AtsScoringService
{
    public const SCORER_VERSION = '2.3';

    /**
     * Shared criteria metadata (max scores + Arabic labels).
     * Used by scoring and by AI prompt builders — do not duplicate elsewhere.
     *
     * @var array<string, array{max: int, label: string}>
     */
    public const CRITERIA_META = [
        'format' => ['max' => 15, 'label' => 'التنسيق وقابلية القراءة'],
        'keywords' => ['max' => 30, 'label' => 'الكلمات المفتاحية والتطابق'],
        'structure' => ['max' => 15, 'label' => 'الهيكل والأقسام'],
        'experience' => ['max' => 20, 'label' => 'جودة الخبرة والإنجازات'],
        'education' => ['max' => 10, 'label' => 'التعليم والشهادات'],
        'summary' => ['max' => 5, 'label' => 'الملخص المهني'],
        'contact' => ['max' => 5, 'label' => 'معلومات التواصل'],
    ];

    /**
     * The only grade table: lowest total (0-100) that earns each grade, highest first.
     * The app must mirror these values (issue #16); change them here only.
     */
    public const GRADE_THRESHOLDS = [
        'A+' => 90,
        'A' => 80,
        'B' => 70,
        'C' => 60,
        'D' => 50,
        'F' => 0,
    ];

    private const JOB_KEYWORDS = [
        'ecommerce' => ['ecommerce', 'e-commerce', 'shopify', 'woocommerce', 'amazon', 'product listing', 'conversion', 'cart', 'marketplace', 'retail', 'campaign'],
        'marketing' => ['marketing', 'campaign', 'brand', 'content', 'social media', 'seo', 'sem', 'ppc', 'google ads', 'meta ads', 'analytics'],
        'software' => ['javascript', 'python', 'php', 'laravel', 'react', 'flutter', 'node', 'sql', 'api', 'git', 'agile', 'scrum', 'backend', 'frontend'],
        'data' => ['sql', 'python', 'tableau', 'power bi', 'excel', 'data analysis', 'machine learning', 'dashboard', 'analytics', 'reporting'],
        'management' => ['leadership', 'team', 'strategy', 'planning', 'budget', 'stakeholder', 'project management', 'roadmap', 'operations'],
        'finance' => ['financial analysis', 'excel', 'sql', 'accounting', 'budget', 'forecast', 'p&l', 'cash flow', 'audit'],
        'hr' => ['recruitment', 'talent acquisition', 'onboarding', 'performance management', 'employee relations', 'hr policies'],
        'sales' => ['sales', 'revenue', 'quota', 'pipeline', 'crm', 'salesforce', 'hubspot', 'prospecting', 'negotiation'],
        'pharmacy' => ['pharmacist', 'dispensing', 'prescription', 'clinical pharmacy', 'drug interactions', 'medication', 'patient counseling', 'inventory', 'pharmacovigilance', 'gmp', 'sfda', 'formulary'],
        'healthcare' => ['patient care', 'clinical', 'diagnosis', 'treatment', 'emr', 'bls', 'acls', 'infection control', 'scfhs', 'medical records', 'patient safety', 'triage'],
        'engineering' => ['autocad', 'revit', 'design', 'site supervision', 'specifications', 'qa/qc', 'hse', 'project engineering', 'technical drawings', 'mep', 'primavera', 'saudi council of engineers'],
        'legal' => ['legal', 'contracts', 'litigation', 'compliance', 'governance', 'grc', 'tenders', 'arbitration', 'regulatory', 'corporate law', 'legal drafting', 'saudi labor law'],
        'supply_chain' => ['supply chain', 'procurement', 'logistics', 'warehouse', 'inventory', 'customs clearance', 'freight', 'sourcing', 'vendor management', 'erp', 'incoterms', 'shipping'],
        'hospitality' => ['hospitality', 'hotel operations', 'guest experience', 'event management', 'conferences', 'tourism', 'travel', 'food safety', 'haccp', 'culinary', 'housekeeping', 'banquet'],
        'administration' => ['administration', 'executive support', 'government relations', 'qiwa', 'muqeem', 'gosi', 'customer service', 'call center', 'data entry', 'scheduling', 'correspondence', 'crm'],
        'education' => ['teaching', 'curriculum', 'training', 'instructional design', 'e-learning', 'translation', 'localization', 'assessment', 'lecturing', 'academic research', 'pedagogy', 'lms'],
        'creative' => ['graphic design', 'adobe photoshop', 'illustrator', 'after effects', 'motion graphics', 'video editing', 'premiere pro', 'photography', 'videography', 'copywriting', 'branding', 'storyboard'],
        'general' => [
            'communication', 'coordination', 'management', 'leadership', 'planning', 'quality',
            'safety', 'compliance', 'training', 'reporting', 'documentation', 'collaboration',
            'operations', 'analysis',
            'تواصل', 'تنسيق', 'إدارة', 'قيادة', 'تخطيط', 'جودة',
            'سلامة', 'امتثال', 'تدريب', 'تقارير', 'توثيق', 'تعاون',
            'عمليات', 'تحليل',
        ],
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function jobKeywords(): array
    {
        return self::JOB_KEYWORDS;
    }

    /**
     * @return array<string, array{max: int, label: string}>
     */
    public static function criteriaMeta(): array
    {
        return self::CRITERIA_META;
    }

    public static function categoryLabel(string $category): string
    {
        return match ($category) {
            'ecommerce' => 'التجارة الإلكترونية',
            'marketing' => 'التسويق',
            'software' => 'تطوير البرمجيات',
            'data' => 'البيانات والتحليلات',
            'management' => 'الإدارة والقيادة',
            'finance' => 'المالية والمحاسبة',
            'hr' => 'الموارد البشرية',
            'sales' => 'المبيعات وتطوير الأعمال',
            'pharmacy' => 'الصيدلة',
            'healthcare' => 'الرعاية الصحية والطب',
            'engineering' => 'الهندسة',
            'legal' => 'القانون والامتثال',
            'supply_chain' => 'سلاسل الإمداد واللوجستيات',
            'hospitality' => 'الضيافة والسياحة والفعاليات',
            'administration' => 'الإدارة المساندة وخدمة العملاء',
            'education' => 'التعليم والتدريب والترجمة',
            'creative' => 'التصميم الإبداعي والإعلام',
            default => 'عام (كفاءات مهنية مشتركة)',
        };
    }

    /**
     * Normalize Arabic text by stripping tatweel, diacritics, and unifying alef/teh marbuta (SIRATI-88).
     */
    public static function normalizeArabic(string $text): string
    {
        // Strip tatweel (kashida)
        $text = preg_replace('/\x{0640}/u', '', $text) ?? $text;
        // Strip diacritics / tashkeel
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text) ?? $text;
        // Normalize alef variants [إأآا] -> ا
        $text = preg_replace('/[إأآ]/u', 'ا', $text) ?? $text;
        // Normalize teh marbuta [ة] -> ه
        $text = preg_replace('/ة/u', 'ه', $text) ?? $text;

        return $text;
    }

    /** Loose mention of a summary anywhere in the text (summaryScore() stub credit only). */
    private const SUMMARY_MENTION_PATTERN = '/\b(summary|profile|objective|overview|about me|about|professional summary)\b|(?:^|[\s،:\-])(?:وال|بال|لل|ال|و|ب|ل)?(?:ملخص(?:\s+مهني)?|نبذه(?:\s+(?:مهنيه|عني))?|هدف(?:\s+مهني)?|عني|سيره ذاتيه)\b/iu';

    /**
     * Words that name a section, in priority order. A line is a heading only when EVERY word on it
     * is heading vocabulary, so "Technical Skills" opens Skills but the role "Technical Lead" is
     * content. Arabic is listed normalized (see normalizeArabic()) and without its prefixes.
     * "languages" and "other" end the previous section for achievement counting but are not scored.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const HEADING_WORDS = [
        ['experience', 'experience experiences employment خبره خبرات خبراتي خبرتي'],
        ['education', 'education educational degree degrees تعليم تعليمي مؤهل مؤهلات موهل موهلات مؤهلاتي درجات'],
        ['skills', 'skill skills competency competencies competence expertise tool tools technology technologies مهاره مهارات مهاراتي كفاءه كفاءات قدرات ادوات'],
        ['summary', 'summary profile objective objectives overview about ملخص نبذه هدف اهداف عني سيره'],
        ['certifications', 'certification certifications certificate certificates license licenses licence licences accreditation accreditations credential credentials award awards شهاده شهادات شهاداتي دوره دورات اعتماد اعتمادات رخصه رخص جوائز'],
        ['languages', 'language languages لغه لغات'],
        ['other', 'project projects achievement achievements accomplishment accomplishments volunteering volunteer internship internships activities publications references interests hobbies مشروع مشاريع انجازات تطوع تطوعي مراجع معرفون هوايات اهتمامات انشطه منشورات'],
        // Weak words: they decide only when nothing above is on the line ("Career Objective" is a summary).
        ['experience', 'career history مسيره تاريخ سجل عمل'],
        ['education', 'academic اكاديمي اكاديميه'],
    ];

    /** Words that may accompany a section name in a heading but never open a section themselves. */
    private const HEADING_MODIFIERS = 'professional work working relevant related key core technical soft hard personal '
        .'job executive brief selected additional other main major my me and of the in on with a background qualification qualifications '
        .'training courses honor honors honours it computer digital area areas statement details information record section '
        .'development industry practical field clinical teaching research leadership management interpersonal abilities ability '
        .'proficiency proficiencies strengths knowledge memberships previous current past present '
        .'مهني مهنيه علمي علميه عملي عمليه وظيفي وظيفيه سابق سابقه حالي حاليه اساسي اساسيه تقني تقنيه فني فنيه شخصي شخصيه '
        .'لغوي لغويه رئيسي رئيسيه عام عامه تنفيذي تنفيذيه تدريبيه تدريب ذاتيه دراسي دراسيه تعليميه خاصه حاسوبيه رقميه قياديه '
        .'تطوير تكريمات تكريم عن و في من';

    /**
     * Seniority / rank words that say nothing about the profession; ignored when matching the
     * target job title against the CV so "Senior Accountant" does not match "Senior Engineer".
     *
     * @var list<string>
     */
    private const TITLE_SENIORITY_WORDS = [
        'senior', 'junior', 'lead', 'principal', 'staff', 'chief', 'head', 'associate', 'assistant',
        'intern', 'trainee', 'entry', 'level', 'executive', 'sr', 'jr',
        'كبير', 'مساعد', 'متدرب', 'رئيسي',
    ];

    /**
     * Metric noun/unit vocabulary shared by quantified-achievement detection (regex alternation).
     */
    private const METRIC_UNIT_ALTERNATION = 'users?|clients?|customers?|patients?|students?|employees?|members?|accounts?|cases?|transactions?|orders?|requests?|calls?|tickets?|leads?|subscribers?|beds?|points?|shifts?|resuscitations?|sessions?|packages?|rfis?|مستخدم|عميل|عملاء|مريض|مرضى|طالب|طلاب|موظف|موظفين|معاملة|معاملات|طلب|طلبات|تذكرة|تذاكر|مشترك|مشتركين|صفقة|صفقات|سرير|نقطة|نقاط|حالة|حالات|مطور|مطورين|جلسة|جلسات';

    private const ACTION_VERBS = [
        'led', 'managed', 'developed', 'built', 'created', 'increased', 'reduced', 'improved', 'launched', 'optimized', 'implemented', 'analyzed',
        'trained', 'supervised', 'directed', 'designed', 'automated', 'saved', 'negotiated', 'delivered', 'administered', 'resolved', 'instructed', 'coordinated', 'monitored',
        'قدت', 'أدرت', 'طورت', 'أنشأت', 'رفعت', 'خفضت', 'حسنت', 'أطلقت', 'نفذت', 'حللت',
        'دربت', 'أشرفت', 'وجهت', 'صممت', 'أتمتت', 'وفرت', 'فاوضت', 'سلمت', 'أعددت', 'نسقت', 'راقبت', 'حققت', 'ساعدت', 'نظمت',
        'تطوير', 'إدارة', 'تصميم', 'قيادة', 'تحليل', 'تنفيذ', 'بناء', 'تحسين', 'تأسيس', 'إطلاق', 'تدريب', 'تنظيم', 'تنسيق', 'إشراف', 'أتمتة', 'توفير', 'رفع', 'خفض', 'تقديم',
    ];

    /**
     * A bullet item ("- Built tools") or a role/company line ("Technical Lead - Acme Corp",
     * "Engineer | Acme") is content, never a section heading.
     */
    private static function looksLikeBulletOrRoleLine(string $line): bool
    {
        if (preg_match('/^(?:[•▪●◦·]|[\-*–—](?![\-–—*=]))\s*\S/u', $line)) {
            return true;
        }

        if (preg_match('/^\d+[.)]\s+\S/u', $line)) {
            return true;
        }

        return (bool) preg_match('/\s[\-–—|]\s/u', $line);
    }

    /**
     * The section a line opens (a HEADING_WORDS name), or null when the line is content.
     */
    private static function headingSection(string $line): ?string
    {
        $line = trim($line);
        if (mb_strlen($line) > 45
            || str_contains($line, '،')
            || str_contains($line, ',')
            || self::looksLikeBulletOrRoleLine($line)) {
            return null;
        }

        static $vocabulary = null;
        if ($vocabulary === null) {
            $vocabulary = ['modifiers' => array_flip(explode(' ', self::HEADING_MODIFIERS)), 'sections' => []];
            foreach (self::HEADING_WORDS as [$name, $words]) {
                $vocabulary['sections'][] = [$name, array_flip(explode(' ', $words))];
            }
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', self::normalizeArabic(mb_strtolower($line)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 5) {
            return null;
        }

        $found = null;
        foreach ($words as $word) {
            // Arabic attaches "and/the/with/for" to the word: accept it with or without them.
            $forms = array_unique([$word, (string) preg_replace('/^(?:وال|بال|لل|ال|و|ب|ل)(?=\p{Arabic}{3})/u', '', $word)]);
            $rank = null;
            foreach ($vocabulary['sections'] as $index => [, $names]) {
                if (array_intersect_key(array_flip($forms), $names) !== []) {
                    $rank = $index;
                    break;
                }
            }
            if ($rank === null && array_intersect_key(array_flip($forms), $vocabulary['modifiers']) === []) {
                return null;
            }
            if ($rank !== null && ($found === null || $rank < $found)) {
                $found = $rank;
            }
        }

        return $found === null ? null : $vocabulary['sections'][$found][0];
    }

    /**
     * Extract sections and their contained lines from resume text.
     *
     * @return array<string, array{heading: string, lines: list<string>, content: string}>
     */
    public function extractSections(string $resumeText): array
    {
        $lines = preg_split('/\R/u', $resumeText) ?: [];
        $sections = [];
        $currentSection = null;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $matched = self::headingSection($trimmed);
            if (in_array($matched, ['languages', 'other'], true)) {
                $matched = null;
            }

            if ($matched !== null && $matched !== $currentSection) {
                $currentSection = $matched;
                if (! isset($sections[$currentSection])) {
                    $sections[$currentSection] = [
                        'heading' => $trimmed,
                        'lines' => [],
                    ];
                }
                continue;
            }

            if ($currentSection !== null) {
                $sections[$currentSection]['lines'][] = $trimmed;
            }
        }

        foreach ($sections as $name => $data) {
            $sections[$name]['content'] = implode("\n", $data['lines']);
        }

        return $sections;
    }

    /**
     * @param  string|null  $categoryHint  Authoritative category (e.g. from users.job_title.category).
     *                                     When set and valid, skips free-text inference.
     * @param  string|null  $jobDescription  Optional job posting text. When provided, keyword
     *                                       coverage is scored against terms extracted from it
     *                                       instead of the hardcoded category list (SIRATI-90).
     */
    public function scoreDocument(CvDocument $document, ?string $categoryHint = null, ?string $jobDescription = null): array
    {
        return $this->scoreInput(
            ScoreInput::fromCvDocument($document, $categoryHint, $jobDescription),
        );
    }

    public function score(string $resumeText, string $jobTitle, ?string $categoryHint = null, ?string $jobDescription = null): array
    {
        return $this->scoreInput(new ScoreInput(
            resumeText: $resumeText,
            targetJobTitle: $jobTitle,
            categoryHint: $categoryHint,
            jobDescription: $jobDescription,
        ));
    }

    public function scoreInput(ScoreInput $input): array
    {
        // One digit script for every check below: "٢٠٢٠" is a year and "٢٥٪" is a percentage.
        $resumeText = str_replace('٪', '%', ArabicIndicDigits::normalize($input->resumeText));
        $jobTitle = $input->targetJobTitle;
        $categoryHint = $input->categoryHint;
        $jobDescription = $input->jobDescription;

        $text = mb_strtolower($resumeText);
        $lines = array_values(array_filter(preg_split('/\R/u', $resumeText) ?: [], fn ($line) => trim($line) !== ''));
        $category = $this->jobCategory($jobTitle, $categoryHint);

        $jobTerms = $this->extractJobTerms((string) $jobDescription);
        $keywordSource = $jobTerms !== [] ? 'job_description' : 'category';
        $keywords = $keywordSource === 'job_description' ? $jobTerms : self::JOB_KEYWORDS[$category];

        $extractedSections = $this->extractSections($resumeText);

        $formatScore = $this->formatScore($resumeText, $lines);
        [$structureScore, $sections] = $this->structureScore($resumeText, $text, $extractedSections);
        [$experienceScore, $verbCount, $quantifiedCount] = $this->experienceScore($resumeText);
        $educationScore = $this->educationScore($resumeText);
        $summaryScore = $this->summaryScore($resumeText, $extractedSections);
        $contactScore = $this->contactScore($resumeText);

        [$keywordScore, $foundKeywords, $missingKeywords, $rawCoverage] = $this->keywordScore(
            $resumeText,
            $text,
            $jobTitle,
            $keywords,
            $category,
            $sections,
            $quantifiedCount,
            $lines,
            $extractedSections,
            $keywordSource,
        );

        $scoresByKey = [
            'format' => $formatScore,
            'keywords' => $keywordScore,
            'structure' => $structureScore,
            'experience' => $experienceScore,
            'education' => $educationScore,
            'summary' => $summaryScore,
            'contact' => $contactScore,
        ];

        $criteria = [];
        foreach (self::CRITERIA_META as $key => $meta) {
            $criteria[$key] = [
                'key' => $key,
                'score' => $scoresByKey[$key],
                'max' => $meta['max'],
                'label' => $meta['label'],
            ];
        }

        $total = array_sum(array_column($criteria, 'score'));
        $grade = self::gradeFor($total);

        // job_match is pure coverage of the JD's terms — stripped of title-match / early-mention
        // bonuses that are still counted in `total` (SIRATI-90, SIRATI-91): "you matched 6 of 12
        // JD terms". Without JD terms there is no job to match, so it is null rather than coverage
        // of the generic category list (issue #16, ATS_SCORING_REVIEW.md §9).
        $jobMatch = $keywordSource === 'job_description' ? (int) round($rawCoverage * 100) : null;

        return [
            'total' => $total,
            'grade' => $grade,
            'scorer_version' => $input->scorerVersion,
            'job_match' => $jobMatch,
            'category' => $category,
            'category_label' => self::categoryLabel($category),
            'keyword_source' => $keywordSource,
            'criteria' => $criteria,
            'strengths' => $this->strengths($foundKeywords, $sections, $verbCount, $quantifiedCount, $educationScore, $summaryScore, $resumeText),
            'weaknesses' => $this->weaknesses($keywordScore, $sections, $verbCount, $quantifiedCount, $resumeText),
            'keywords_found' => $foundKeywords,
            'keywords_missing' => array_slice($missingKeywords, 0, 10),
            'quick_wins' => $this->quickWins($keywordScore, $missingKeywords, $sections, $quantifiedCount, $resumeText),
        ];
    }

    /**
     * Infer (or accept) a job category key from AtsScoringService::JOB_KEYWORDS.
     * Defaults to 'general' instead of 'marketing' (SIRATI-89).
     *
     * @param  string|null  $categoryHint  When provided and valid, wins over free-text inference.
     */
    private function jobCategory(string $jobTitle, ?string $categoryHint = null): string
    {
        if ($categoryHint !== null && array_key_exists($categoryHint, self::JOB_KEYWORDS)) {
            return $categoryHint;
        }

        return self::inferCategory($jobTitle);
    }

    /**
     * Infer a JOB_KEYWORDS category key from a free-text job title ('general' when unknown).
     * Also used by the job-posting matcher so postings share the users' category vocabulary.
     */
    public static function inferCategory(string $jobTitle): string
    {
        $normalizedTitle = self::normalizeArabic($jobTitle);
        $title = mb_strtolower($jobTitle.' '.$normalizedTitle);

        return match (true) {
            (bool) preg_match('/ecommerce|e-commerce|متجر|تجار[ةه]/u', $title) => 'ecommerce',
            (bool) preg_match('/(?<!super)(?<!hyper)(?<!mini)market|\bbrand|content|social media|\bseo\b|\bppc\b|advertis|تسويق/u', $title) => 'marketing',
            // Pharmacy before healthcare ("medical representative"); software before engineering
            // ("solutions architect"); engineering before healthcare ("biomedical engineer").
            (bool) preg_match('/pharma|drug|regulatory affairs|medical rep|صيدي?ل|دواء|دوائي|أدوية|ادويه|دعاي[ةه]\s*طبي[ةه]|ش[ؤو]ون\s*تنظيمي[ةه]/u', $title) => 'pharmacy',
            (bool) preg_match('/software|developer|programmer|frontend|backend|fullstack|laravel|flutter|devops|solutions? architect|cloud|network|cyber|qa engineer|qa automation|test automation|helpdesk|help desk|technical support|\bit\s+(?:manager|support|specialist|technician|director|officer)|information technology|database|\bdba\b|systems? administrator|sysadmin|ui\/ux|\bux\b|ui designer|\berp\b|\bsap\b|odoo|برمج[ةه]|مبرمج|مطور|مهندس\s+برمجيات|حلول\s+تقني[ةه]|سحاب|شبكات|سيبراني|ضمان\s+جود[ةه]|دعم\s+فني|قواعد\s+بيانات|تجرب[ةه]\s+مستخدم|تقني[ةه]\s+المعلومات|مس[ؤو]ول\s+[أا]نظم[ةه]|استشاري\s+[أا]نظم[ةه]/u', $title) => 'software',
            (bool) preg_match('/civil|structural|mechanical|electrical|chemical|industrial engineer|petroleum|biomedical|\bmep\b|hvac|architect|site engineer|project engineer|\bhse\b|safety engineer|qa\/qc|مدني|إنشائي|انشائي|ميكانيك|كهرب|كيميائي|بترول|معماري|مهندس\s+(?:موقع|سلام[ةه]|ضبط|مشاريع|[أا]جهز[ةه]|تكييف|صناعي)/u', $title) => 'engineering',
            (bool) preg_match('/doctor|physician|practitioner|nurs|medical|clinic|hospital(?!ity)|dentist|dental|radiolog|therap|dietitian|nutrition|infection|laborator|paramedic|patient|health(?!\s*(?:and|&)\s*safety)|ممرض|تمريض|(?<!\p{L})(?:ال)?طبي|مستشفى|أسنان|اسنان|أشعة|اشعه|علاج|تغذي[ةه]|عدوى|مختبر|صحي|إسعاف|اسعاف|مسعف/u', $title) => 'healthcare',
            (bool) preg_match('/\blawyer\b|legal|counsel|\bgrc\b|compliance|contracts?\s*(?:&|and)?\s*tenders?|محام[يى]?|قانون|حوكم[ةه]|امتثال|عقود\s+ومناقصات/u', $title) => 'legal',
            (bool) preg_match('/procurement|supply chain|logistics|warehouse|customs clearance|مشتريات|سلاسل\s+[إا]مداد|لوجست|مستودعات|مخلّص\s+جمركي|مخلص\s+جمركي/u', $title) => 'supply_chain',
            (bool) preg_match('/hospitality|hotel|events?\s*(?:&|and)?\s*conferences?|tourism|travel|\bchef\b|ضياف[ةه]|فندق|فعاليات|م[ؤو]تمرات|سياح[ةه]|سفر|شيف/u', $title) => 'hospitality',
            (bool) preg_match('/secretary|administrative assistant|government relations|\bgro\b|customer service|call center|data entry|سكرتير|مساعد\s+[إا]داري|علاقات\s+حكومي[ةه]|خدم[ةه]\s+عملاء|مركز\s+اتصال|مدخل\s+بيانات|[إا]دخال\s+بيانات/u', $title) => 'administration',
            (bool) preg_match('/teacher|trainer|lecturer|instructional designer|translator|معلم|مدرب|محاضر|مصمم\s+تعليمي|مترجم/u', $title) => 'education',
            (bool) preg_match('/graphic designer|motion graphics|video editor|photographer|videographer|copywriter|جرافيك|موشن\s+جرافيك|مونتير|مصور|محتوى\s+[إا]علاني/u', $title) => 'creative',
            // Finance before data: "Financial Analyst" / "محلل ائتمان" are finance roles, not data roles.
            (bool) preg_match('/financ|accountant|\bcredit\b|investment|treasur|internal audit|محاسب|(?<!\p{L})(?:ال)?مالي|[إا]ئتمان|استثمار|خزين[ةه]|مدقق\s+داخلي/u', $title) => 'finance',
            (bool) preg_match('/data|analyst|analytics|machine learning|\bml\b|\bai\b|artificial intelligence|تحليل|بيانات|(?<!\p{L})محلل|ذكاء\s+اصطناعي|ذكاء\s+[أا]عمال|تعلم\s+[آا]لي/u', $title) => 'data',
            (bool) preg_match('/\bhr\b|human resources|talent|recruiter|بشري[ةه]|موارد/u', $title) => 'hr',
            (bool) preg_match('/sales|business development|مبيعات/u', $title) => 'sales',
            (bool) preg_match('/manager|director|head|lead|رئيس|مدير|[إا]دار[ةه]/u', $title) => 'management',
            default => 'general',
        };
    }

    private function formatScore(string $resumeText, array $lines): int
    {
        $words = preg_split('/\s+/u', trim($resumeText)) ?: [];
        $wordCount = count($words);
        $lineCount = count($lines);

        $score = 0;

        // Substantive content volume (not a bare outline or keyword paragraph)
        if ($wordCount >= 200) {
            $score += 5;
        } elseif ($wordCount >= 100) {
            $score += 3;
        } elseif ($wordCount >= 40) {
            $score += 1;
        }

        // Structural line distribution
        if ($lineCount >= 12) {
            $score += 3;
        } elseif ($lineCount >= 6) {
            $score += 2;
        }

        // Pacing & formatting (healthy avg line between 25 and 110 chars)
        $charCount = mb_strlen($resumeText);
        $avgLineLength = $lineCount > 0 ? ($charCount / $lineCount) : 0;
        if ($avgLineLength >= 25 && $avgLineLength <= 110) {
            $score += 4;
        } elseif ($avgLineLength > 0 && $avgLineLength < 140) {
            $score += 2;
        }

        // List / bullet formatting presence
        $hasBullets = false;
        foreach ($lines as $line) {
            $t = trim($line);
            if (preg_match('/^(?:[\-\•\*\–\—]|\d+[.)])\s+/u', $t)) {
                $hasBullets = true;
                break;
            }
        }
        if ($hasBullets) {
            $score += 3;
        }

        // Anti-duplication penalty: penalize identical long sentences repeated across sections
        $longLines = array_values(array_filter(array_map('trim', $lines), fn ($l) => mb_strlen($l) > 35));
        $uniqueLongLines = array_unique($longLines);
        if (count($longLines) > 0 && count($uniqueLongLines) < count($longLines)) {
            $score = max(0, $score - 4);
        }

        return min(15, max(0, $score));
    }

    private function keywordScore(
        string $resumeText,
        string $text,
        string $jobTitle,
        array $keywords,
        string $category,
        array $sections = [],
        int $quantifiedCount = 0,
        array $lines = [],
        array $extractedSections = [],
        string $keywordSource = 'category',
    ): array {
        // For 'general' category keywords, filter by dominant body script so predominantly English CVs
        // (even with an Arabic target job title or name) are not penalized by Arabic tokens,
        // and predominantly Arabic CVs (even with Latin emails/URLs) are not penalized by English tokens.
        // Never filter user-supplied job description terms.
        $effectiveKeywords = $keywords;
        // Label => every wording that earns it. Only category keywords have translations; terms from
        // a job description are matched exactly as the poster wrote them.
        $wordings = [];
        $script = $keywordSource === 'category' ? $this->dominantScript($resumeText, $jobTitle) : null;
        if ($keywordSource === 'category' && $category !== 'general' && $script !== 'latin') {
            $arabicTerms = self::arabicCategoryTerms()[$category] ?? [];
            $effectiveKeywords = [];
            foreach ($keywords as $kw) {
                $forms = $arabicTerms[$kw] ?? [];
                $label = $script === 'arabic' && $forms !== [] ? $forms[0] : $kw;
                $effectiveKeywords[] = $label;
                $wordings[$label] = [$kw, ...$forms];
            }
        }
        $mentions = function (string $raw, string $keyword) use ($wordings): bool {
            $lower = mb_strtolower($raw);
            $normalized = self::normalizeArabic($raw);
            foreach ($wordings[$keyword] ?? [$keyword] as $wording) {
                if ($this->matchKeyword($raw, $lower, $normalized, $wording)) {
                    return true;
                }
            }

            return false;
        };

        if ($category === 'general' && $keywordSource === 'category') {
            if ($script === 'latin') {
                $effectiveKeywords = array_values(array_filter($keywords, fn ($kw) => ! preg_match('/\p{Arabic}/u', $kw)));
            } elseif ($script === 'arabic') {
                $effectiveKeywords = array_values(array_filter($keywords, fn ($kw) => (bool) preg_match('/\p{Arabic}/u', $kw)));
            }
        }

        $found = [];
        foreach ($effectiveKeywords as $kw) {
            if ($mentions($resumeText, $kw)) {
                $found[] = $kw;
            }
        }
        $found = array_values(array_unique($found));

        $missing = array_values(array_diff($effectiveKeywords, $found));

        $ratio = count($effectiveKeywords) > 0 ? (count($found) / count($effectiveKeywords)) : 0;
        // Preserve the raw coverage BEFORE any bonuses or curve are applied, so the caller can
        // report a clean "you matched X% of terms" number as job_match (SIRATI-91).
        $rawCoverage = $ratio;
        // Smooth concave/diminishing-returns curve on ratio for the base 21 keyword points
        // (21 + 6 title + 3 early mention = the 30-point criterion maximum, B34).
        $concaveRatio = $ratio > 0 ? (1 - exp(-2.2 * $ratio)) / (1 - exp(-2.2)) : 0.0;
        $score = (int) round(21 * $concaveRatio);

        // Seniority words ("senior", "lead"...) carry no profession signal: ignore them so a title
        // like "Senior Accountant" gets no free points from an unrelated "Senior ..." CV.
        $seniority = array_flip(self::TITLE_SENIORITY_WORDS);
        $titleWords = array_values(array_filter(
            preg_split('/\s+/u', mb_strtolower($jobTitle)) ?: [],
            fn ($word) => ! isset($seniority[trim($word, ".,;:()[]\"'")]),
        ));
        $titleMatch = collect($titleWords)->contains(fn ($word) => mb_strlen($word) > 3 && str_contains($text, $word));

        if ($titleMatch) {
            $score += 6;
        }

        // Early mention: check if any found keyword or title word appears in the first 500 chars
        $top500 = mb_substr($text, 0, 500);
        $earlyFound = collect($found)->contains(fn ($keyword) => $mentions(mb_substr($resumeText, 0, 500), $keyword));

        if ($earlyFound || ($titleMatch && collect($titleWords)->contains(fn ($w) => mb_strlen($w) > 3 && str_contains($top500, $w)))) {
            $score += 3;
        }

        $words = preg_split('/\s+/u', trim($resumeText)) ?: [];
        $totalWords = count($words);
        $foundCount = count($found);
        $density = $totalWords > 0 ? ($foundCount / $totalWords) : 0;

        // Anti-stuffing & keyword placement guard (SIRATI-87, v2.1):
        // Decoupled from quantifiedCount === 0 so missing metrics are penalized once in
        // experienceScore() rather than double-penalizing keywords.
        $hasValidExperience = (bool) ($sections['experience'] ?? false);
        $inExperience = 0;

        if ($hasValidExperience) {
            $expContent = trim((string) ($extractedSections['experience']['content'] ?? ''));
            if ($expContent !== '') {
                foreach ($found as $kw) {
                    if ($mentions($expContent, $kw)) {
                        $inExperience++;
                    }
                }
            }
        }

        // 1. Placement check: if a valid experience section exists and >= 4 keywords were found
        //    globally, but ZERO of them appear in experience (skills/summary-only dump), cap score.
        if ($hasValidExperience && $foundCount >= 4 && $inExperience === 0) {
            $score = min(12, $score);
        }

        // 2. Blatant density / stub stuffing check:
        //    - Ultra-short stub (<= 5 lines),
        //    - Extreme keyword density (> 0.14 distinct matched keywords per word), or
        //    - Compact keyword-heavy text (< 120 words, >= 7 keywords) lacking grounded experience
        //      or carrying a stuffed summary.
        $summaryContent = trim((string) ($extractedSections['summary']['content'] ?? ''));
        $isUngroundedCompactStuffing = $totalWords < 120
            && $foundCount >= 7
            && (! $hasValidExperience || $inExperience === 0 || $this->isStuffedSummary($summaryContent));

        if ($density > 0.14 || $isUngroundedCompactStuffing || count($lines) <= 5) {
            $score = min(6, $score);
        }

        return [min(30, max(0, $score)), $found, $missing, $rawCoverage];
    }

    /**
     * Extract informative terms from a job description for keyword scoring (SIRATI-90).
     *
     * Returns curated phrases plus unigrams and repeated bigrams, lower-cased,
     * stopword-filtered, deduplicated, and capped at 25 terms. Bigrams win over their
     * component unigrams when both are present (a bigram is a stronger, more specific signal).
     *
     * The extractor uses literal phrase aliases — no stemming or TF-IDF — to score
     * the CV against terms the poster actually wrote, not against a static category list.
     * If more sophistication is needed later (n-gram frequency, phrase mining, embedding
     * similarity), the return type is stable: swap the internals without touching callers.
     *
     * @return list<string>
     */
    public function extractJobTerms(string $jobDescription): array
    {
        $trimmed = trim($jobDescription);
        if ($trimmed === '') {
            return [];
        }

        $catalog = self::jobTermCatalog();
        $stopSet = array_flip($catalog['stopwords']);

        // Lowercase and separate URLs, emails, and bullet markers without joining words,
        // and normalise Arabic (tatweel, diacritics, alef/teh) so terms match the CV
        // scoring path.
        $text = mb_strtolower($jobDescription);
        $text = preg_replace('/https?:\/\/\S+/u', ';', $text) ?? $text;
        $text = preg_replace('/[\w.+-]+@[\w-]+\.\w+/u', ';', $text) ?? $text;
        $text = preg_replace('/[•●▪◦◊★☆♦·]/u', ';', $text) ?? $text;
        $text = self::normalizeArabic($text);

        // Match curated phrases before unigrams, longest aliases first. These are
        // literal catalog entries, with Unicode boundaries and flexible whitespace.
        $aliases = [];
        foreach ($catalog['phrases'] as $canonical => $variants) {
            foreach ($variants as $variant) {
                $aliases[$variant] = $canonical;
            }
        }
        $phraseWords = array_unique([...array_keys($aliases), ...array_filter($catalog['stopwords'], fn (string $word): bool => str_contains($word, ' '))]);
        usort($phraseWords, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $patterns = array_map(self::literalPhrasePattern(...), $phraseWords);
        $pattern = '/'.implode('|', $patterns).'|[\p{L}\p{N}+#]+|[^\s\p{L}\p{N}+#]+/u';
        preg_match_all($pattern, $text, $matches);

        $unigramFreq = $bigramFreq = $phraseFreq = [];
        $unigramFirstSeen = $bigramFirstSeen = $phraseFirstSeen = [];
        $covered = [];
        $prev = null;
        foreach ($matches[0] as $order => $token) {
            $t = preg_replace('/\s+/u', ' ', $token);
            if (isset($aliases[$t])) {
                $canonical = $aliases[$t];
                $phraseFreq[$canonical] = ($phraseFreq[$canonical] ?? 0) + 1;
                $phraseFirstSeen[$canonical] ??= $order;
                foreach ($catalog['phrases'][$canonical] as $variant) {
                    foreach (preg_split('/[^\p{L}\p{N}+#]+/u', $variant) as $part) {
                        $covered[$part] = true;
                    }
                }
                $prev = null;

                continue;
            }
            // Punctuation, short words, and stopwords break adjacency; removing
            // them must never manufacture a technical phrase or a repeated bigram.
            if (isset($stopSet[$t]) || mb_strlen($t) < 3
                || preg_match('/^\p{N}+$|[^\p{L}\p{N}+#]/u', $t)) {
                $prev = null;

                continue;
            }
            $unigramFreq[$t] = ($unigramFreq[$t] ?? 0) + 1;
            $unigramFirstSeen[$t] ??= $order;
            if ($prev !== null) {
                $bg = $prev.' '.$t;
                $bigramFreq[$bg] = ($bigramFreq[$bg] ?? 0) + 1;
                $bigramFirstSeen[$bg] ??= $order;
            }
            $prev = $t;
        }

        // Only keep bigrams that appear MORE THAN ONCE. A single-occurrence bigram is
        // noise from the JD's word order ("apis laravel" from a sentence), whereas a
        // repeated bigram is a genuine phrase the poster used more than once
        // ("distributed systems" mentioned in both responsibilities and requirements).
        $keptBigrams = array_filter($bigramFreq, static fn (int $f): bool => $f >= 2);

        // Bigrams win over their constituent unigrams — but only KEPT bigrams. If
        // "cloud platform" is a repeated phrase, drop bare "cloud" and "platform" so
        // the CV isn't double-credited; if it appeared once, keep the unigrams.
        foreach (array_keys($keptBigrams) as $bg) {
            foreach (explode(' ', $bg) as $part) {
                $covered[$part] = true;
            }
        }

        $terms = [];
        foreach ($phraseFreq as $phrase => $freq) {
            $terms[] = ['term' => $phrase, 'freq' => $freq, 'order' => $phraseFirstSeen[$phrase], 'len' => count(explode(' ', $phrase)) + 1];
        }
        foreach ($keptBigrams as $bg => $freq) {
            $terms[] = ['term' => $bg, 'freq' => $freq, 'order' => $bigramFirstSeen[$bg], 'len' => 2];
        }
        foreach ($unigramFreq as $ug => $freq) {
            if (isset($covered[$ug])) {
                continue;
            }
            $terms[] = ['term' => $ug, 'freq' => $freq, 'order' => $unigramFirstSeen[$ug], 'len' => 1];
        }

        // Rank: higher frequency first; ties broken by longer term (bigram > unigram),
        // then by earlier appearance (JDs usually front-load the important stuff).
        usort($terms, static function (array $a, array $b): int {
            if ($a['freq'] !== $b['freq']) {
                return $b['freq'] <=> $a['freq'];
            }
            if ($a['len'] !== $b['len']) {
                return $b['len'] <=> $a['len'];
            }

            return $a['order'] <=> $b['order'];
        });

        return array_slice(array_map(static fn (array $t): string => $t['term'], $terms), 0, 25);
    }

    /** Literal data only: no guessing Arabic spelling or logical/visual order. */
    private static function jobTermCatalog(): array
    {
        static $catalog = null;
        if ($catalog === null) {
            $data = require __DIR__.'/../../resources/ats/job_terms.php';
            $normalize = fn (string $term): string => self::normalizeArabic(mb_strtolower($term));
            $catalog = ['stopwords' => array_map($normalize, $data['stopwords']), 'phrases' => []];
            foreach ($data['phrases'] as $canonical => $aliases) {
                $catalog['phrases'][$normalize($canonical)] = array_unique(array_map($normalize, [$canonical, ...$aliases]));
            }
        }

        return $catalog;
    }

    /**
     * Arabic wording per category and English keyword; the first form is the label shown to users.
     *
     * @return array<string, array<string, list<string>>>
     */
    private static function arabicCategoryTerms(): array
    {
        static $terms = null;

        return $terms ??= require __DIR__.'/../../resources/ats/category_terms_ar.php';
    }

    private static function literalPhrasePattern(string $phrase): string
    {
        return '(?<![\p{L}\p{N}+#])'.str_replace(' ', '\s+', preg_quote($phrase, '/')).'(?![\p{L}\p{N}+#])';
    }

    private function matchKeyword(string $rawText, string $lowerText, string $normalizedText, string $keyword): bool
    {
        $kw = mb_strtolower(trim($keyword));
        if ($kw === '') {
            return false;
        }

        $canonical = self::normalizeArabic($kw);
        $aliases = self::jobTermCatalog()['phrases'][$canonical] ?? null;
        if ($aliases !== null) {
            $pattern = '/'.implode('|', array_map(self::literalPhrasePattern(...), $aliases)).'/u';

            if (preg_match($pattern, self::normalizeArabic($lowerText))) {
                return true;
            }
            // Arabic phrases may still carry an attached prefix ("وتحليل البيانات"), checked below.
            if (! preg_match('/\p{Arabic}/u', $canonical)) {
                return false;
            }
        }

        // Common English keyword stems
        $stemPattern = match ($kw) {
            'communication' => 'communicat\w*',
            'coordination' => 'coordinat\w*',
            'management' => 'manag\w*',
            'leadership' => 'lead\w*',
            'planning' => 'plan\w*',
            'quality' => 'quality|qa',
            'safety' => 'safety|safe',
            'compliance' => 'complian\w*',
            'training' => 'train\w*',
            'reporting' => 'report\w*',
            'documentation' => 'document\w*',
            'collaboration' => 'collaborat\w*',
            'operations' => 'operat\w*',
            'analysis' => 'analy\w*',
            'marketing' => 'market\w*',
            'campaign' => 'campaign\w*',
            'development' => 'develop\w*',
            'testing' => 'test\w*',
            'analytics' => 'analytic\w*',
            'accounting' => 'account\w*',
            'recruitment' => 'recruit\w*',
            'api' => 'apis?|rest(?:ful)?',
            'sql' => 'mysql|postgresql|sqlite|sql',
            'backend' => 'backend|back-end|خلفي\w*',
            'frontend' => 'frontend|front-end|أمامي\w*',
            default => null,
        };

        if ($stemPattern !== null && preg_match('/(?:\b|^)(?:'.$stemPattern.')(?:\b|$)/iu', $rawText)) {
            return true;
        }

        if (preg_match('/'.self::literalPhrasePattern($kw).'/u', $lowerText)) {
            return true;
        }

        // Check Arabic keywords with clitics and normalization
        $normalizedKw = self::normalizeArabic($kw);
        if (preg_match('/\p{Arabic}/u', $normalizedKw)) {
            $arStem = match ($normalizedKw) {
                'تواصل' => 'تواصل',
                'تنسيق' => 'تنسيق|نسق',
                'اداره' => 'ادار\w*|ادرت|مدير',
                'قياده' => 'قياد\w*|قدت',
                'تخطيط' => 'تخطيط|خطط',
                'جوده' => 'جود[هة]',
                'سلامه' => 'سلام[هة]',
                'تحليل' => 'تحليل|حلل',
                'امتثال' => 'امتثال|التزام',
                'تدريب' => 'تدريب|درب',
                'تقارير' => 'تقارير|تقرير',
                'توثيق' => 'توثيق|وثق',
                'تعاون' => 'تعاون|تعاونت',
                'عمليات' => 'عمليات|تشغيل',
                default => str_replace(' ', '\s+', preg_quote($normalizedKw, '/')),
            };

            $arPattern = '/(?<![\p{L}\p{N}])(?:وال|بال|لل|ال|و|ب|ل)?(?:'.$arStem.')(?![\p{L}\p{N}])/iu';
            if (preg_match($arPattern, $normalizedText) || preg_match($arPattern, $rawText)) {
                return true;
            }
        }

        return false;
    }

    private function structureScore(string $resumeText, string $text, array $extractedSections = []): array
    {
        $score = 0;
        $sections = [];

        $expContent = trim($extractedSections['experience']['content'] ?? '');
        $summaryContent = trim($extractedSections['summary']['content'] ?? '');
        $eduContent = trim($extractedSections['education']['content'] ?? '');
        $skillsContent = trim($extractedSections['skills']['content'] ?? '');

        // Check if experience is an identical copy of summary (sham section)
        // Only a sham when the experience body is (near-)identical to the summary: a short summary
        // merely quoted inside a genuine, much longer Experience section must not discard it.
        $isExpDuplicate = $summaryContent !== ''
            && $expContent !== ''
            && str_contains($expContent, $summaryContent)
            && mb_strlen($summaryContent) >= 0.8 * mb_strlen($expContent);

        if (isset($extractedSections['experience']) && mb_strlen($expContent) >= 20 && ! $isExpDuplicate) {
            $sections['experience'] = true;
            $score += 4;
        }

        if (isset($extractedSections['education']) && mb_strlen($eduContent) >= 15) {
            $sections['education'] = true;
            $score += 3;
        }

        if (isset($extractedSections['skills']) && mb_strlen($skillsContent) >= 15) {
            $sections['skills'] = true;
            $score += 3;
        }

        // Check if summary is substantive and not a run-on keyword dump
        if (isset($extractedSections['summary']) && mb_strlen($summaryContent) >= 15) {
            if (! $this->isStuffedSummary($summaryContent)) {
                $sections['summary'] = true;
                $score += 2;
            }
        }

        if (isset($extractedSections['certifications']) && mb_strlen(trim($extractedSections['certifications']['content'] ?? '')) >= 10) {
            $sections['certifications'] = true;
            $score += 1;
        }

        // Header / intro presence in top 3 lines
        $firstLines = array_slice(array_filter(preg_split('/\R/u', $resumeText) ?: [], fn ($l) => trim($l) !== ''), 0, 3);
        $hasTopHeader = collect($firstLines)->contains(fn ($l) => $this->hasEmail($l) || $this->hasPhone($l) || preg_match('/linkedin/i', $l));
        if ($hasTopHeader) {
            $score += 1;
        }

        // Logical ordering: experience before education
        $normalizedResume = self::normalizeArabic($resumeText);
        $expCandidates = array_filter([
            mb_strpos($text, 'experience'),
            mb_strpos($normalizedResume, 'خبر'),
        ], static fn (int|false $pos): bool => $pos !== false);
        $expPos = $expCandidates !== [] ? min($expCandidates) : false;

        $eduCandidates = array_filter([
            mb_strpos($text, 'education'),
            mb_strpos($normalizedResume, 'مؤهل'),
            mb_strpos($normalizedResume, 'موهل'),
            mb_strpos($normalizedResume, 'تعليم'),
        ], static fn (int|false $pos): bool => $pos !== false);
        $eduPos = $eduCandidates !== [] ? min($eduCandidates) : false;

        if (isset($sections['experience']) && isset($sections['education']) && $expPos !== false && $eduPos !== false && $expPos < $eduPos) {
            $score += 2;
        } elseif (isset($sections['education']) || isset($sections['experience'])) {
            $score += 1;
        }

        // Penalty if primary section (experience) is missing or a sham duplicate
        if (! isset($sections['experience'])) {
            $score = max(0, $score - 2);
        }

        return [min(15, max(0, $score)), $sections];
    }

    private function experienceScore(string $resumeText): array
    {
        $score = 0;
        preg_match_all('/\b(19|20)\d{2}\b/u', $resumeText, $dates);
        $dateCount = count($dates[0]);

        if ($dateCount >= 2) {
            $score += 4;
        } elseif ($dateCount === 1) {
            $score += 2;
        }

        $verbCount = $this->countActionVerbs($resumeText);

        if ($verbCount >= 5) {
            $score += 5;
        } elseif ($verbCount >= 2) {
            $score += 4;
        } elseif ($verbCount === 1) {
            $score += 2;
        }

        // Distinct bullets containing real metrics (SIRATI-87)
        $quantifiedCount = $this->countQuantifiedAchievements($resumeText);

        if ($quantifiedCount >= 5) {
            $score += 11;
        } elseif ($quantifiedCount >= 4) {
            $score += 10;
        } elseif ($quantifiedCount >= 3) {
            $score += 9;
        } elseif ($quantifiedCount >= 1) {
            $score += 4;
        }

        return [min(20, $score), $verbCount, $quantifiedCount];
    }

    private function countActionVerbs(string $resumeText): int
    {
        $normalized = self::normalizeArabic($resumeText);
        $count = 0;

        foreach (self::ACTION_VERBS as $verb) {
            $patternEn = '/\b'.preg_quote($verb, '/').'\b/iu';
            // In Arabic, support optional و/ف prefix and normalized forms
            $normalizedVerb = self::normalizeArabic($verb);
            $patternAr = '/(?<![\p{L}\p{N}])(?:و|ف)?'.preg_quote($normalizedVerb, '/').'(?![\p{L}\p{N}])/iu';

            if (preg_match($patternEn, $resumeText) || preg_match($patternAr, $normalized)) {
                $count++;
            }
        }

        return $count;
    }

    private function lineHasActionVerb(string $line): bool
    {
        $normalizedLine = self::normalizeArabic($line);

        foreach (self::ACTION_VERBS as $verb) {
            $patternEn = '/\b'.preg_quote($verb, '/').'\b/iu';
            $normalizedVerb = self::normalizeArabic($verb);
            $patternAr = '/(?<![\p{L}\p{N}])(?:و|ف)?'.preg_quote($normalizedVerb, '/').'(?![\p{L}\p{N}])/iu';

            if (preg_match($patternEn, $line) || preg_match($patternAr, $normalizedLine)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count distinct achievement bullets carrying a genuine metric (SIRATI-87).
     * Excludes phone numbers, PO boxes, postal codes, and year tokens.
     */
    private function countQuantifiedAchievements(string $resumeText): int
    {
        $lines = preg_split('/\R/u', $resumeText) ?: [];
        $counted = 0;
        $section = null;

        foreach ($lines as $line) {
            $trimmed = trim($line);
            $heading = self::headingSection($trimmed);
            if ($heading !== null || preg_match('/^#{1,2}\s/u', $trimmed)) {
                $section = $heading;

                continue;
            }
            if ($trimmed === '' || mb_strlen($trimmed) < 6) {
                continue;
            }

            // Ratings are not achievements: "Excel 90%", "English 75%", a 95% grade. In these sections
            // only a sentence with an action verb counts, never a short "label NN%" row.
            if (in_array($section, ['skills', 'languages', 'education'], true)
                && (! $this->lineHasActionVerb($trimmed)
                    || (preg_match('/\d\s*[%٪]\W*$/u', $trimmed) && count(preg_split('/\s+/u', $trimmed) ?: []) <= 6))) {
                continue;
            }

            // Exclude lines with email, phone, URL/linkedin, PO box, postal code
            if ($this->hasEmail($trimmed)
                || $this->hasPhone($trimmed)
                || preg_match('/(?:https?:\/\/|linkedin\.com|github\.com|p\.?o\.?\s*box|ص\.?ب|رمز بريدي|postal code)/iu', $trimmed)) {
                continue;
            }

            // Exclude lines that are purely date headers (e.g. 2021 – Present, 2018 - 2021)
            if (preg_match('/^(?:\d{4}\s*[-—–]\s*(?:\d{4}|present|حتى الآن|الآن)?)$/iu', $trimmed)
                || preg_match('/^(?:\d{1,2}[\/.]\d{4}\s*[-—–]\s*(?:\d{1,2}[\/.]\d{4}|present|حتى الآن|الآن)?)$/iu', $trimmed)) {
                continue;
            }

            // A line is a quantified achievement if it contains a metric:
            // 1. Percentage (e.g. 25%, 30.5%, 25 بالمئة)
            $hasPercentage = (bool) preg_match('/\d+(?:\.\d+)?\s*(?:%|بالمئة|بالمائة|في المائة|في المئة)/u', $trimmed);
            // 2. Currency (e.g. $40M, 3,500,000 SAR, 250,000 ريال)
            $hasCurrency = (bool) preg_match('/(?:[\$€£]|SAR|AED|USD|ر\.س|ريال)\s*\d[\d,.]*[kmbt]?\b|(?<![\p{L}\p{N}])\d[\d,.]*\s*(?:SAR|AED|USD|ر\.س|ريال|دولار|k|m|b|مليون|ألف)\b/iu', $trimmed);
            // 3. Multiplier (e.g. 2x, 3x, 3 أضعاف)
            $hasMultiplier = (bool) preg_match('/\b\d+(?:\.\d+)?x\b|\b\d+(?:\.\d+)?\s*(?:ضعف|أضعاف)\b/iu', $trimmed);
            // 4. Quantified duration with metric context (e.g. 15 hours per week, 50+ emergency resuscitations)
            $hasDuration = (bool) preg_match('/\b\d+\+?\s*(?:hours?|hrs?|ساعات|أسابيع|أيام)\b/iu', $trimmed);

            // 5. Explicit metric units or quantified objects
            $hasUnitOrNoun = (bool) preg_match('/\b('.self::METRIC_UNIT_ALTERNATION.')\b/iu', $trimmed);

            // Check for numbers that are NOT dates: strip MM/YYYY (and YYYY/MM) tokens first, then
            // 4-digit years (19xx, 20xx) — except a number directly followed by a metric unit
            // ("2000 patients" is a count, not a year).
            $nonYearNumbers = preg_replace(
                '/(?<!\d)(?:0?[1-9]|1[0-2])\s*[\/.]\s*(?:19|20)\d{2}(?!\d)|(?<!\d)(?:19|20)\d{2}\s*[\/.]\s*(?:0?[1-9]|1[0-2])(?!\d)/u',
                ' ',
                $trimmed,
            ) ?? $trimmed;
            $nonYearNumbers = preg_replace(
                '/\b(19|20)\d{2}\b(?!\s*(?:'.self::METRIC_UNIT_ALTERNATION.')\b)/iu',
                '',
                $nonYearNumbers,
            ) ?? $nonYearNumbers;
            $hasNumber = (bool) preg_match('/\b\d+(?:\.\d+)?\+?\b/u', $nonYearNumbers);

            $hasActionVerb = $this->lineHasActionVerb($trimmed);

            if ($hasPercentage || $hasCurrency || $hasMultiplier || $hasDuration || ($hasNumber && ($hasUnitOrNoun || $hasActionVerb))) {
                $counted++;
            }
        }

        return $counted;
    }

    private function educationScore(string $resumeText): int
    {
        $score = 0;
        $normalized = self::normalizeArabic($resumeText);

        if (preg_match('/\b(bachelor\w*|master\w*|phd\w*|mba\w*|bsc\w*|msc\w*|bsn\w*|pharm\.?\s?d|b\.?\s?pharm\w*|m\.?\s?pharm\w*|doctor\s+of\s+pharmacy|بكالوريوس|ماجستير|دكتوراه)\b/iu', $resumeText)
            || preg_match('/(?:وال|بال|لل|ال|و|ب|ل)?(?:بكالوريوس|ماجستير|دكتوراه)/u', $normalized)) {
            $score += 4;
        } elseif (preg_match('/\b(diploma\w*|associate\w*|degrees?|دبلوم)\b/iu', $resumeText)
            || preg_match('/(?:وال|بال|لل|ال|و|ب|ل)?دبلوم/u', $normalized)) {
            $score += 2;
        }

        if (preg_match('/\b(19|20)\d{2}\b/u', $resumeText)) {
            $score += 1;
        }

        if (preg_match('/\b(certif\w*|license\w*|licence\w*|accreditat\w*|credential\w*|awards?|(?:google|microsoft|aws|amazon\s+web\s+services|salesforce|hubspot|meta)\s+(?:certified|certificate|certification|associate|practitioner|solutions?\s+architect)|pmp|cpa|cfa|cma|cpd|scfhs|bls|acls|cpr|osha|sce|etec|شهادة|اعتماد)\b/iu', $resumeText)
            || preg_match('/(?:وال|بال|لل|ال|و|ب|ل)?(?:شهاده|شهادات|اعتماد|رخصه|ترخيص)/u', $normalized)) {
            $score += 5;
        }

        return min(10, $score);
    }

    private function summaryScore(string $resumeText, array $extractedSections = []): int
    {
        $normalized = self::normalizeArabic($resumeText);
        $pattern = self::SUMMARY_MENTION_PATTERN;

        if (! isset($extractedSections['summary']) && ! preg_match($pattern, $resumeText) && ! preg_match($pattern, $normalized)) {
            return 0;
        }

        $summaryContent = trim($extractedSections['summary']['content'] ?? '');
        if ($summaryContent === '') {
            return 1; // Heading present but empty or stub
        }

        $words = preg_split('/\s+/u', $summaryContent) ?: [];
        $wordCount = count($words);

        if ($wordCount < 8) {
            return 1;
        }

        // Check for keyword-stuffed run-on sentences or bare keyword lists in summary (SIRATI-87)
        if ($this->isStuffedSummary($summaryContent)) {
            return 1; // Stuffed keyword list masquerading as a summary
        }

        if ($wordCount >= 20 && $wordCount <= 140) {
            return 5;
        } elseif ($wordCount >= 10) {
            return 3;
        }

        return 2;
    }

    private function contactScore(string $resumeText): int
    {
        $score = 0;

        if ($this->hasEmail($resumeText)) {
            $score += 2;
        }

        if ($this->hasPhone($resumeText)) {
            $score += 1;
        }

        if (preg_match('/linkedin\.com\/in\//iu', $resumeText)) {
            $score += 2;
        }

        return min(5, $score);
    }

    private function strengths(array $foundKeywords, array $sections, int $verbCount, int $quantifiedCount, int $educationScore, int $summaryScore, string $resumeText): array
    {
        $strengths = [];

        if (count($foundKeywords) >= 4) {
            $strengths[] = 'تغطية جيدة للكلمات المفتاحية: '.implode('، ', array_slice($foundKeywords, 0, 4));
        }

        if ($verbCount >= 3) {
            $strengths[] = 'استخدام مناسب لأفعال إنجاز قوية في قسم الخبرات.';
        }

        if (($sections['experience'] ?? false) && ($sections['education'] ?? false) && ($sections['skills'] ?? false)) {
            $strengths[] = 'الأقسام الأساسية موجودة: الخبرات، التعليم، والمهارات.';
        }

        if ($quantifiedCount >= 3) {
            $strengths[] = "تم رصد {$quantifiedCount} مؤشرات رقمية، وهذا يرفع قوة السيرة.";
        }

        if ($this->hasEmail($resumeText) && $this->hasPhone($resumeText)) {
            $strengths[] = 'معلومات التواصل الأساسية موجودة.';
        }

        if ($educationScore >= 8) {
            $strengths[] = 'قسم التعليم والشهادات قوي ومكتمل.';
        }

        if ($summaryScore >= 4) {
            $strengths[] = 'الملخص المهني واضح ومناسب للطول المطلوب.';
        }

        return $strengths ?: ['السيرة قابلة للقراءة ويمكن تحسينها بسرعة بإضافة الأقسام والكلمات المفتاحية الناقصة.'];
    }

    private function weaknesses(int $keywordScore, array $sections, int $verbCount, int $quantifiedCount, string $resumeText): array
    {
        $weaknesses = [];

        if ($quantifiedCount < 3) {
            $weaknesses[] = ['priority' => 'high', 'issue' => 'الإنجازات الرقمية قليلة.', 'fix' => 'أضف نسباً وأرقاماً مثل: رفعت المبيعات 25% أو خفضت وقت المعالجة 30%.'];
        }

        if (! preg_match('/linkedin\.com\/in\//iu', $resumeText)) {
            $weaknesses[] = ['priority' => 'high', 'issue' => 'رابط LinkedIn مفقود.', 'fix' => 'أضف رابط LinkedIn في أعلى السيرة بجانب البريد والجوال.'];
        }

        if ($keywordScore < 18) {
            $weaknesses[] = ['priority' => 'high', 'issue' => 'تطابق الكلمات المفتاحية منخفض.', 'fix' => 'ادمج الكلمات المناسبة من إعلان الوظيفة داخل الملخص والخبرات.'];
        }

        if (! ($sections['summary'] ?? false)) {
            $weaknesses[] = ['priority' => 'medium', 'issue' => 'الملخص المهني مفقود.', 'fix' => 'أضف ملخصاً من 3 إلى 4 أسطر يبدأ بالمسمى الوظيفي وسنوات الخبرة.'];
        }

        if ($verbCount < 3) {
            $weaknesses[] = ['priority' => 'medium', 'issue' => 'الأفعال القوية قليلة في الخبرات.', 'fix' => 'ابدأ نقاط الخبرة بأفعال مثل: طورت، نفذت، حسنت، أدرت.'];
        }

        return $weaknesses;
    }

    private function quickWins(int $keywordScore, array $missingKeywords, array $sections, int $quantifiedCount, string $resumeText): array
    {
        return array_values(array_filter([
            ! preg_match('/linkedin\.com\/in\//iu', $resumeText) ? 'أضف رابط LinkedIn في الهيدر مباشرة.' : null,
            $quantifiedCount < 3 ? 'حوّل المهام إلى إنجازات رقمية: حسّنت الأداء 25% بدلاً من حسّنت الأداء.' : null,
            $keywordScore < 18 && $missingKeywords ? 'أضف كلمات مفتاحية مناسبة مثل: '.implode('، ', array_slice($missingKeywords, 0, 3)).'.' : null,
            ! ($sections['summary'] ?? false) ? 'أضف ملخصاً مهنياً قصيراً في بداية السيرة.' : null,
        ]));
    }

    public static function gradeFor(int $total): string
    {
        foreach (self::GRADE_THRESHOLDS as $grade => $floor) {
            if ($total >= $floor) {
                return $grade;
            }
        }

        return array_key_last(self::GRADE_THRESHOLDS);
    }

    /**
     * Detect whether a summary is a stuffed keyword dump rather than natural prose (SIRATI-87).
     *
     * Distinguishes real multi-sentence prose (which may naturally contain 4+ conjunctions)
     * from run-on conjunction chains ("A and B and C and D...") and bare comma-delimited keyword dumps.
     */
    private function isStuffedSummary(string $summaryContent): bool
    {
        $trimmed = trim($summaryContent);
        if ($trimmed === '') {
            return false;
        }

        // 1. Conjunction chain: 3+ conjunctions separated only by 1-3 word items ("X and Y and Z and W")
        if (preg_match('/\b(?:and|و)\b(?:\s+\S+){1,3}\s+\b(?:and|و)\b(?:\s+\S+){1,3}\s+\b(?:and|و)\b/iu', $trimmed)) {
            return true;
        }

        // 2. Extreme conjunction density across the summary
        $sentences = array_values(array_filter(
            preg_split('/[.!?؛\n]+/u', $trimmed) ?: [],
            static fn (string $s): bool => trim($s) !== '',
        ));
        $sentenceCount = max(1, count($sentences));
        $words = preg_split('/\s+/u', $trimmed) ?: [];
        $wordCount = max(1, count($words));

        preg_match_all('/\b(?:and|و)\b/iu', $trimmed, $conjMatches);
        $conjunctionCount = count($conjMatches[0] ?? []);

        if ($conjunctionCount >= 5 && ($conjunctionCount / $sentenceCount >= 3.5 || ($conjunctionCount / $wordCount) >= 0.22)) {
            return true;
        }

        // 3. Bare comma/delimiter keyword dump: 6+ short delimiter-separated fragments with no prose sentence
        $segments = array_values(array_filter(
            preg_split('/[,،|•]+/u', $trimmed) ?: [],
            static fn (string $s): bool => trim($s) !== '',
        ));
        if (count($segments) >= 6) {
            $segmentWordCounts = array_map(
                static fn (string $s): int => count(preg_split('/\s+/u', trim($s)) ?: []),
                $segments,
            );
            $avgSegmentWords = array_sum($segmentWordCounts) / count($segmentWordCounts);
            $maxSegmentWords = max($segmentWordCounts);

            if ($avgSegmentWords <= 2.5 && $maxSegmentWords <= 4) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect dominant script ('latin', 'arabic', or 'mixed') of the CV body.
     *
     * Excludes emails, URLs, and standalone target job title lines so a single
     * foreign-script title or Latin email address does not distort script detection.
     */
    private function dominantScript(string $resumeText, string $jobTitle = ''): string
    {
        $titleLower = mb_strtolower(trim($jobTitle));
        $lines = preg_split('/\R/u', $resumeText) ?: [];
        $bodyLines = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if ($titleLower !== '' && mb_strtolower($trimmed) === $titleLower) {
                continue;
            }
            $bodyLines[] = $trimmed;
        }

        $body = implode("\n", $bodyLines);
        $body = preg_replace('/https?:\/\/\S+/iu', ' ', $body) ?? $body;
        $body = preg_replace('/(?:www\.|linkedin\.com|github\.com)\/\S+/iu', ' ', $body) ?? $body;
        $body = preg_replace('/[\w.+-]+@[\w-]+\.\w+/u', ' ', $body) ?? $body;

        $latinCount = preg_match_all('/[a-zA-Z]/u', $body) ?: 0;
        $arabicCount = preg_match_all('/\p{Arabic}/u', $body) ?: 0;
        $totalLetters = $latinCount + $arabicCount;

        if ($totalLetters === 0) {
            return 'mixed';
        }

        if (($latinCount / $totalLetters) >= 0.75) {
            return 'latin';
        }

        if (($arabicCount / $totalLetters) >= 0.75) {
            return 'arabic';
        }

        return 'mixed';
    }

    private function hasEmail(string $text): bool
    {
        return (bool) preg_match('/[\w.+-]+@[\w-]+\.\w+/u', $text);
    }

    private function hasPhone(string $text): bool
    {
        // Strip month-year, ISO, DMY, and year ranges before matching phone shapes.
        $cleaned = preg_replace([
            '/(?<!\d)(?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}\s*[-–—\/]\s*(?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])\s*[-–—\/]\s*(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])[.\/-](?:0?[1-9]|[12]\d|3[01])(?!\d)/u',
            '/(?<!\d)(?:0?[1-9]|[12]\d|3[01])[.\/-](?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}\s*[-–—\/]\s*(?:19|20)\d{2}(?!\d)/u',
        ], ' ', $text) ?? $text;

        if (! preg_match_all('/(?<!\d)(\+?\d[\d\s\-().]{7,18}\d)(?!\d)/u', $cleaned, $matches)) {
            return false;
        }

        foreach ($matches[1] as $candidate) {
            if (preg_match('/^\s*(?:19|20)\d{2}\s*[-–—\/]\s*(?:19|20)\d{2}\s*$/u', $candidate)) {
                continue;
            }

            $digits = preg_replace('/\D/', '', $candidate) ?? '';
            $digitCount = strlen($digits);
            $minDigits = str_starts_with(trim($candidate), '+') ? 8 : 9;

            if ($digitCount >= $minDigits && $digitCount <= 15) {
                return true;
            }
        }

        return false;
    }
}
