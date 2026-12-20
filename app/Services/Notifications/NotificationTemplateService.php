<?php

namespace App\Services\Notifications;

use App\Services\I18n\ServerText;
use App\Support\DailyNotificationCandidate;
use App\Support\NotificationText;

/**
 * Notification copy as catalog labels (Abobker85/Sirati#12), so it follows the
 * reader's app language and is editable in the admin Labels page.
 */
class NotificationTemplateService
{
    /**
     * Every templated title and the bodies sent with it, most specific first.
     * Used to recognise text stored before keys were kept.
     */
    public const TEMPLATES = [
        'serverNotifyFirstAnalysisTitle' => ['serverNotifyFirstAnalysisBody'],
        'serverNotifyLowScoreTitle' => ['serverNotifyLowScoreBodyScoreTip', 'serverNotifyLowScoreBodyTip', 'serverNotifyLowScoreBodyScore', 'serverNotifyLowScoreBody'],
        'serverNotifyAnalysisToCvTitle' => ['serverNotifyAnalysisToCvBody'],
        'serverNotifyStaleCvTitle' => ['serverNotifyStaleCvBody'],
        'serverNotifyMatchingJobTitle' => ['serverNotifyMatchingJobBodyTitleCompany', 'serverNotifyMatchingJobBodyTitle', 'serverNotifyMatchingJobBody'],
        'serverNotifyEducationTitle' => ['serverNotifyEducationBodyTitle', 'serverNotifyEducationBody'],
        'serverNotifyTipTitle' => ['serverNotifyTipBody'],
        'serverNotifyCvReadyTitle' => ['serverNotifyCvReadyBody'],
        'serverNotifyCvFailedTitle' => ['serverNotifyCvFailedBody'],
        'serverNotifyNewJobTitle' => ['serverNotifyNewJobBodyLocationCompany', 'serverNotifyNewJobBodyLocation', 'serverNotifyNewJobBodyCompany', 'serverNotifyNewJobBody'],
        'serverNotifySmartJobTitle' => ['serverNotifySmartJobBodyCompany', 'serverNotifySmartJobBody'],
        'serverNotifyFieldJobTitle' => ['serverNotifyFieldJobBodyCompanyCity', 'serverNotifyFieldJobBodyCompany', 'serverNotifyFieldJobBodyCity', 'serverNotifyFieldJobBody'],
        'serverNotifyFieldJobFallbackTitle' => ['serverNotifyFieldJobBodyCompanyCity', 'serverNotifyFieldJobBodyCompany', 'serverNotifyFieldJobBodyCity', 'serverNotifyFieldJobBody'],
        'serverNotifyCityDigestTitle' => ['serverNotifyCityDigestBodyCityRole', 'serverNotifyCityDigestBodyCity'],
        'serverNotifyCityDigestTitleNear' => ['serverNotifyCityDigestBodyNear'],
        'serverNotifyCityDigestTitleRemote' => ['serverNotifyCityDigestBodyRemote'],
        'serverNotifyCityDigestTitleNational' => ['serverNotifyCityDigestBodyNational'],
    ];

    /**
     * Natural Arabic and English field labels for canonical job categories
     * from AtsScoringService::jobKeywords() (excluding 'general').
     *
     * @var array<string, array{ar: string, en: string}>
     */
    public const CATEGORY_FIELD_LABELS = [
        'healthcare' => ['ar' => 'المجال الطبي', 'en' => 'Healthcare'],
        'pharmacy' => ['ar' => 'مجال الصيدلة', 'en' => 'Pharmacy'],
        'engineering' => ['ar' => 'المجال الهندسي', 'en' => 'Engineering'],
        'software' => ['ar' => 'مجال التقنية والبرمجيات', 'en' => 'Software & Tech'],
        'data' => ['ar' => 'مجال البيانات والتحليلات', 'en' => 'Data & Analytics'],
        'finance' => ['ar' => 'المجال المالي والمحاسبي', 'en' => 'Finance & Accounting'],
        'hr' => ['ar' => 'مجال الموارد البشرية', 'en' => 'Human Resources'],
        'marketing' => ['ar' => 'مجال التسويق', 'en' => 'Marketing'],
        'sales' => ['ar' => 'مجال المبيعات', 'en' => 'Sales'],
        'management' => ['ar' => 'المجال الإداري والقيادي', 'en' => 'Management'],
        'legal' => ['ar' => 'المجال القانوني', 'en' => 'Legal'],
        'supply_chain' => ['ar' => 'سلاسل الإمداد واللوجستيات', 'en' => 'Supply Chain & Logistics'],
        'education' => ['ar' => 'مجال التعليم والتدريب', 'en' => 'Education & Training'],
        'creative' => ['ar' => 'مجال التصميم والإعلام', 'en' => 'Design & Media'],
        'ecommerce' => ['ar' => 'التجارة الإلكترونية', 'en' => 'E-Commerce'],
        'hospitality' => ['ar' => 'مجال الضيافة والسياحة', 'en' => 'Hospitality & Tourism'],
        'administration' => ['ar' => 'الإدارة وخدمة العملاء', 'en' => 'Administration & Support'],
    ];

    public static function categoryFieldLabel(?string $category, string $language = 'ar'): ?string
    {
        $key = strtolower(trim((string) $category));
        if ($key === '' || $key === 'general' || ! isset(self::CATEGORY_FIELD_LABELS[$key])) {
            return null;
        }

        $lang = str_starts_with(strtolower(trim($language)), 'en') ? 'en' : 'ar';

        return self::CATEGORY_FIELD_LABELS[$key][$lang];
    }

    /**
     * @return array{title: string, body: string}
     */
    public function render(DailyNotificationCandidate $candidate, string $language): array
    {
        $text = $this->text($candidate, $language);

        return ['title' => $text->title($language), 'body' => $text->body($language)];
    }

    public function text(DailyNotificationCandidate $candidate, ?string $language = null): NotificationText
    {
        $ctx = $candidate->context;

        return match ($candidate->templateKey) {
            'first_analysis' => new NotificationText('serverNotifyFirstAnalysisTitle', 'serverNotifyFirstAnalysisBody'),
            'low_ats_score' => $this->lowScore($ctx),
            'analysis_to_cv' => new NotificationText('serverNotifyAnalysisToCvTitle', 'serverNotifyAnalysisToCvBody'),
            'stale_cv' => new NotificationText('serverNotifyStaleCvTitle', 'serverNotifyStaleCvBody'),
            'matching_job' => $this->matchingJob($ctx),
            'city_daily_digest' => $this->cityDailyDigest($ctx, $language),
            'relevant_education' => $this->education($ctx),
            default => new NotificationText('serverNotifyTipTitle', 'serverNotifyTipBody'),
        };
    }

    /** A new job pushed as soon as it is aggregated. No company or place is invented. */
    public function newJob(string $jobTitle, ?string $company, ?string $location): NotificationText
    {
        $params = array_filter([
            'jobTitle' => $this->safeTip($jobTitle) ?? '',
            'company' => $this->safeTip($company),
            'location' => $this->safeTip($location),
        ], fn ($value) => $value !== null);

        $body = match (true) {
            isset($params['company'], $params['location']) => 'serverNotifyNewJobBodyLocationCompany',
            isset($params['location']) => 'serverNotifyNewJobBodyLocation',
            isset($params['company']) => 'serverNotifyNewJobBodyCompany',
            default => 'serverNotifyNewJobBody',
        };

        return new NotificationText('serverNotifyNewJobTitle', $body, $params);
    }

    /**
     * A high-match smart job alert displaying match percentage, job title,
     * optional company (never invented), and a direct "Tailor my CV" CTA.
     */
    public function smartJobAlert(string $jobTitle, ?string $company, int $matchPercent): NotificationText
    {
        $percent = max(0, min(100, $matchPercent));
        $params = array_filter([
            'matchPercent' => (string) $percent,
            'jobTitle' => $this->safeTip($jobTitle) ?? '',
            'company' => $this->safeTip($company),
        ], fn ($value) => $value !== null);

        $body = isset($params['company'])
            ? 'serverNotifySmartJobBodyCompany'
            : 'serverNotifySmartJobBody';

        return new NotificationText('serverNotifySmartJobTitle', $body, $params);
    }

    /**
     * A field/category-aware job notification with a natural field heading
     * and a clear job title (plus company / city when present).
     */
    public function fieldJobAlertText(
        string $jobTitle,
        ?string $category,
        ?string $company = null,
        ?string $city = null,
        string $language = 'ar',
    ): NotificationText {
        $field = self::categoryFieldLabel($category, $language);
        $params = array_filter([
            'field' => $field,
            'jobTitle' => $this->safeTip($jobTitle) ?? '',
            'company' => $this->safeTip($company),
            'city' => $this->safeTip($city),
        ], fn ($value) => $value !== null);

        $titleKey = $field !== null
            ? 'serverNotifyFieldJobTitle'
            : 'serverNotifyFieldJobFallbackTitle';

        $bodyKey = match (true) {
            isset($params['company'], $params['city']) => 'serverNotifyFieldJobBodyCompanyCity',
            isset($params['company']) => 'serverNotifyFieldJobBodyCompany',
            isset($params['city']) => 'serverNotifyFieldJobBodyCity',
            default => 'serverNotifyFieldJobBody',
        };

        return new NotificationText($titleKey, $bodyKey, $params);
    }

    /**
     * Render a field/category-aware job alert in the requested language.
     *
     * @return array{title: string, body: string}
     */
    public function fieldJobAlert(
        string $jobTitle,
        ?string $category,
        ?string $company = null,
        ?string $city = null,
        string $language = 'ar',
    ): array {
        $text = $this->fieldJobAlertText($jobTitle, $category, $company, $city, $language);

        return [
            'title' => $text->title($language),
            'body' => $text->body($language),
        ];
    }

    /**
     * Recognises a title and body sent before keys were stored, in any bundled
     * language, and recovers the values. Null when it is not templated text
     * (for example an admin broadcast).
     */
    public function recognise(string $title, string $body, ServerText $text): ?NotificationText
    {
        foreach (['ar', 'en'] as $language) {
            foreach (self::TEMPLATES as $titleKey => $bodyKeys) {
                $titleParams = self::match($text->get($titleKey, [], $language), $title);
                if ($titleParams === null) {
                    continue;
                }
                foreach ($bodyKeys as $bodyKey) {
                    $bodyParams = self::match($text->get($bodyKey, [], $language), $body);
                    if ($bodyParams !== null) {
                        return new NotificationText($titleKey, $bodyKey, array_merge($titleParams, $bodyParams));
                    }
                }
            }
        }

        return null;
    }

    /** @return array<string, string>|null the placeholder values when $value is $template filled in */
    private static function match(string $template, string $value): ?array
    {
        $parts = preg_split('/\{(\w+)\}/u', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        $pattern = '';
        foreach ($parts as $i => $part) {
            $pattern .= $i % 2 === 0 ? preg_quote($part, '/') : '(?<'.$part.'>.+?)';
        }

        if (preg_match('/^'.$pattern.'$/su', $value, $m) !== 1) {
            return null;
        }

        return array_filter($m, fn ($key) => is_string($key), ARRAY_FILTER_USE_KEY);
    }

    private function lowScore(array $ctx): NotificationText
    {
        $score = $ctx['score'] ?? null;
        $params = array_filter([
            'score' => is_numeric($score) ? (string) $score : null,
            'tip' => $this->safeTip($ctx['tip'] ?? null),
        ], fn ($value) => $value !== null);

        $body = match (true) {
            isset($params['score'], $params['tip']) => 'serverNotifyLowScoreBodyScoreTip',
            isset($params['tip']) => 'serverNotifyLowScoreBodyTip',
            isset($params['score']) => 'serverNotifyLowScoreBodyScore',
            default => 'serverNotifyLowScoreBody',
        };

        return new NotificationText('serverNotifyLowScoreTitle', $body, $params);
    }

    private function matchingJob(array $ctx): NotificationText
    {
        $title = $this->safeTip($ctx['job_title'] ?? null);
        $company = $this->safeTip($ctx['company'] ?? null);
        $matchPercent = $ctx['match_percent'] ?? null;

        if ($title !== null && is_numeric($matchPercent)) {
            return $this->smartJobAlert($title, $company, (int) $matchPercent);
        }

        return match (true) {
            $title !== null && $company !== null => new NotificationText('serverNotifyMatchingJobTitle', 'serverNotifyMatchingJobBodyTitleCompany', ['jobTitle' => $title, 'company' => $company]),
            $title !== null => new NotificationText('serverNotifyMatchingJobTitle', 'serverNotifyMatchingJobBodyTitle', ['jobTitle' => $title]),
            default => new NotificationText('serverNotifyMatchingJobTitle', 'serverNotifyMatchingJobBody'),
        };
    }

    private function cityDailyDigest(array $ctx, ?string $language = null): NotificationText
    {
        $scope = (string) ($ctx['scope'] ?? 'city');
        $lang = str_starts_with(strtolower(trim((string) ($language ?? $ctx['language'] ?? 'ar'))), 'en') ? 'en' : 'ar';
        $cityName = $this->safeTip($lang === 'en' ? ($ctx['city_name_en'] ?? $ctx['city_name_ar'] ?? null) : ($ctx['city_name_ar'] ?? $ctx['city_name_en'] ?? null)) ?? '';
        $count = (string) max(1, (int) ($ctx['count'] ?? 1));
        $role = $this->safeTip($lang === 'en' ? ($ctx['role_en'] ?? $ctx['role_ar'] ?? null) : ($ctx['role_ar'] ?? $ctx['role_en'] ?? null));
        $regionLabel = $this->safeTip($lang === 'en' ? ($ctx['region_label_en'] ?? $ctx['region_label_ar'] ?? null) : ($ctx['region_label_ar'] ?? $ctx['region_label_en'] ?? null)) ?? $cityName;

        return match ($scope) {
            'metro', 'region' => new NotificationText(
                'serverNotifyCityDigestTitleNear',
                'serverNotifyCityDigestBodyNear',
                ['city' => $cityName, 'count' => $count, 'regionLabel' => $regionLabel],
            ),
            'remote' => new NotificationText(
                'serverNotifyCityDigestTitleRemote',
                'serverNotifyCityDigestBodyRemote',
                ['city' => $cityName, 'count' => $count],
            ),
            'national' => new NotificationText(
                'serverNotifyCityDigestTitleNational',
                'serverNotifyCityDigestBodyNational',
                ['count' => $count, 'role' => $role ?? ($lang === 'en' ? 'your field' : 'تخصصك')],
            ),
            default => $role !== null
                ? new NotificationText(
                    'serverNotifyCityDigestTitle',
                    'serverNotifyCityDigestBodyCityRole',
                    ['city' => $cityName, 'count' => $count, 'role' => $role],
                )
                : new NotificationText(
                    'serverNotifyCityDigestTitle',
                    'serverNotifyCityDigestBodyCity',
                    ['city' => $cityName, 'count' => $count],
                ),
        };
    }

    private function education(array $ctx): NotificationText
    {
        $title = $this->safeTip($ctx['title'] ?? null);

        return $title !== null
            ? new NotificationText('serverNotifyEducationTitle', 'serverNotifyEducationBodyTitle', ['title' => $title])
            : new NotificationText('serverNotifyEducationTitle', 'serverNotifyEducationBody');
    }

    private function safeTip(mixed $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        // Keep push bodies compact and free of raw markup.
        $text = strip_tags($text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        if (mb_strlen($text) > 120) {
            $text = rtrim(mb_substr($text, 0, 117)).'…';
        }

        return $text;
    }
}
