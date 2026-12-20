<?php

namespace App\Services\Notifications;

use App\Models\CvAnalysis;
use App\Models\EducationContent;
use App\Models\GeneratedCv;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\User;
use App\Support\DailyNotificationCandidate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DailyNotificationCandidateService
{
    /**
     * Minimum keyword hits required to accept a job match.
     * Weak matches hurt retention more than a missed ping.
     */
    public const JOB_MATCH_MIN_SCORE = 2;

    /**
     * Minimum keyword hits for education relevance when the user has interest keywords.
     */
    public const EDUCATION_MATCH_MIN_SCORE = 1;

    /**
     * Per-run memoized lookup sets.
     *
     * DailyNotificationPlanner calls forUser() once per user inside a chunked
     * loop. The published-job list, education list, and job-title taxonomy are
     * IDENTICAL for every user on a given day, so querying them per user turned
     * one query into O(users) queries fetching O(users x rows) of body text.
     * These are resolved once per service instance (one planner run) instead.
     *
     * @var Collection<int, JobNews>|null
     */
    private ?Collection $jobCandidatesMemo = null;

    /** Date the job candidate memo was built for, so a run crossing midnight refetches. */
    private ?string $jobCandidatesMemoDate = null;

    /** @var Collection<int, EducationContent>|null */
    private ?Collection $educationItemsMemo = null;

    /** @var Collection<int, JobTitle>|null */
    private ?Collection $jobTitleTaxonomyMemo = null;

    /** Minimum recent jobs in a city/metro/region/remote scope to satisfy the digest value gate without a role match. */
    public const CITY_DIGEST_MIN_JOBS = 5;

    /** Recency window (hours) for City Daily Digest job counts. */
    public const CITY_DIGEST_WINDOW_HOURS = 48;

    public function __construct(
        private readonly SmartJobMatchScorer $jobScorer,
        private readonly ?CityInferenceService $cityInference = null,
    ) {}

    /**
     * Drop memoized lookup sets.
     *
     * Call between runs in long-lived processes (queue workers, Octane) or in
     * tests that mutate JobNews / EducationContent / JobTitle mid-test.
     */
    public function flushLookupCaches(): void
    {
        $this->jobCandidatesMemo = null;
        $this->jobCandidatesMemoDate = null;
        $this->educationItemsMemo = null;
        $this->jobTitleTaxonomyMemo = null;
        $this->jobScorer->flushCaches();
    }

    /**
     * Published, in-validity job news for today. Memoized per run.
     *
     * @return Collection<int, JobNews>
     */
    private function jobCandidates(): Collection
    {
        $today = today();
        $todayKey = $today->toDateString();

        if ($this->jobCandidatesMemo !== null && $this->jobCandidatesMemoDate === $todayKey) {
            return $this->jobCandidatesMemo;
        }

        $this->jobCandidatesMemoDate = $todayKey;

        $columns = ['id', 'title', 'body', 'company', 'job_title_id', 'category', 'city', 'location', 'is_remote', 'skills_required', 'published_at', 'created_at'];
        if (Schema::hasColumn('job_news', 'city_slugs')) {
            $columns[] = 'city_slugs';
        }

        return $this->jobCandidatesMemo = JobNews::query()
            ->where('is_published', true)
            ->where(function ($q) use ($today) {
                $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today);
            })
            ->where(function ($q) use ($today) {
                $q->whereNull('valid_until')->orWhere('valid_until', '>=', $today);
            })
            ->latest('published_at')
            ->latest('id')
            ->limit(100)
            ->get($columns);
    }

    /**
     * Published education content. Memoized per run.
     *
     * @return Collection<int, EducationContent>
     */
    private function educationItems(): Collection
    {
        return $this->educationItemsMemo ??= EducationContent::query()
            ->where('is_published', true)
            ->latest('id')
            ->limit(50)
            ->get(['id', 'title', 'body', 'target_role']);
    }

    /**
     * Active job-title taxonomy excluding the 'other' catch-all. Memoized per run.
     *
     * @return Collection<int, JobTitle>
     */
    private function jobTitleTaxonomy(): Collection
    {
        return $this->jobTitleTaxonomyMemo ??= JobTitle::query()
            ->active()
            ->where('slug', '!=', 'other')
            ->get(['id', 'slug', 'name_ar', 'name_en', 'category', 'keywords']);
    }

    /**
     * Return all eligible candidates for a user in priority order.
     *
     * matching_job is evaluated before first_analysis so a newly registered user
     * who declared a job title can receive a relevant opening instead of only the
     * generic “analyze your CV” tip. Behavioural CV signals (low score, stale CV,
     * etc.) still outrank job matching when present.
     *
     * @return list<DailyNotificationCandidate>
     */
    public function candidatesForUser(User $user): array
    {
        $candidates = [
            $this->lowAtsScore($user),
            $this->analysisToCv($user),
            $this->staleCv($user),
            $this->matchingJob($user),
            $this->cityDailyDigest($user),
            $this->firstAnalysis($user),
            $this->relevantEducation($user),
            $this->dailyTip(),
        ];

        return array_values(array_filter(
            $candidates,
            static fn (?DailyNotificationCandidate $c): bool => $c !== null,
        ));
    }

    /**
     * Return the highest-priority candidate for a user, or null.
     */
    public function forUser(User $user): ?DailyNotificationCandidate
    {
        return $this->lowAtsScore($user)
            ?? $this->analysisToCv($user)
            ?? $this->staleCv($user)
            ?? $this->matchingJob($user)
            ?? $this->cityDailyDigest($user)
            ?? $this->firstAnalysis($user)
            ?? $this->relevantEducation($user)
            ?? $this->dailyTip();
    }

    private function firstAnalysis(User $user): ?DailyNotificationCandidate
    {
        if ($user->cvAnalyses()->exists()) {
            return null;
        }

        return new DailyNotificationCandidate(
            ruleKey: 'first_analysis',
            templateKey: 'first_analysis',
            type: 'tip',
            actionType: 'screen',
            actionUrl: 'cv-analysis',
        );
    }

    private function lowAtsScore(User $user): ?DailyNotificationCandidate
    {
        /** @var CvAnalysis|null $latest */
        $latest = $user->cvAnalyses()->latest('id')->first();
        if ($latest === null || (int) $latest->score_total >= 70) {
            return null;
        }

        $tip = null;
        $wins = $latest->quick_wins;
        if (is_array($wins) && $wins !== []) {
            $first = $wins[0];
            $tip = is_string($first) ? $first : (is_array($first) ? ($first['text'] ?? $first['title'] ?? null) : null);
        }

        return new DailyNotificationCandidate(
            ruleKey: 'low_ats_score',
            templateKey: 'low_ats_score',
            type: 'analysis',
            actionType: 'screen',
            actionUrl: 'analysis/'.$latest->id,
            context: [
                'score' => (int) $latest->score_total,
                'analysis_id' => $latest->id,
                'tip' => $tip,
            ],
        );
    }

    private function analysisToCv(User $user): ?DailyNotificationCandidate
    {
        /** @var CvAnalysis|null $latest */
        $latest = $user->cvAnalyses()->latest('id')->first();
        if ($latest === null) {
            return null;
        }

        $hasGenerated = $user->generatedCvs()
            ->where('created_at', '>=', $latest->created_at)
            ->exists();

        if ($hasGenerated) {
            return null;
        }

        return new DailyNotificationCandidate(
            ruleKey: 'analysis_to_cv',
            templateKey: 'analysis_to_cv',
            type: 'cv',
            actionType: 'screen',
            actionUrl: 'create-cv',
            context: [
                'analysis_id' => $latest->id,
            ],
        );
    }

    private function staleCv(User $user): ?DailyNotificationCandidate
    {
        /** @var GeneratedCv|null $latest */
        $latest = $user->generatedCvs()->latest('id')->first();
        if ($latest === null || $latest->created_at === null) {
            return null;
        }

        if ($latest->created_at->greaterThan(now()->subDays(7))) {
            return null;
        }

        return new DailyNotificationCandidate(
            ruleKey: 'stale_cv',
            templateKey: 'stale_cv',
            type: 'cv',
            actionType: 'screen',
            actionUrl: 'my-cvs',
            context: [
                'cv_id' => $latest->id,
            ],
        );
    }

    private function matchingJob(User $user): ?DailyNotificationCandidate
    {
        $taxonomy = $this->jobTitleTaxonomy();
        $profile = $this->jobScorer->buildUserProfile($user, $taxonomy);
        if ($profile['keywords'] === [] && $profile['job_title_ids'] === []) {
            return null;
        }

        $candidates = $this->jobCandidates();
        if ($candidates->isEmpty()) {
            return null;
        }

        $notifiedJobIds = $this->jobScorer->notifiedJobIdsForUser($user);
        $minScore = (int) config(
            'smart_notifications.job_match_min_score',
            self::JOB_MATCH_MIN_SCORE,
        );

        $best = null;
        $bestPercent = 0;
        $bestKeywordHits = 0;

        foreach ($candidates as $job) {
            if (isset($notifiedJobIds[(int) $job->id])) {
                continue;
            }

            $scored = $this->jobScorer->score($user, $job, $profile, $taxonomy);
            $meetsRelevance = $scored['keyword_hits'] >= $minScore || $scored['taxonomy_match'];
            if (! $meetsRelevance || $scored['match_percent'] <= 0) {
                continue;
            }

            if ($scored['match_percent'] > $bestPercent
                || ($scored['match_percent'] === $bestPercent && $scored['keyword_hits'] > $bestKeywordHits)) {
                $bestPercent = $scored['match_percent'];
                $bestKeywordHits = $scored['keyword_hits'];
                $best = $job;
            }
        }

        if ($best === null) {
            return null;
        }

        return new DailyNotificationCandidate(
            ruleKey: 'matching_job',
            templateKey: 'matching_job',
            type: 'job',
            actionType: 'screen',
            actionUrl: $this->jobScorer->jobActionUrl((int) $best->id),
            context: [
                'job_id' => $best->id,
                'job_title' => $best->title,
                'company' => $best->company,
                'match_score' => $bestKeywordHits,
                'match_percent' => $bestPercent,
            ],
        );
    }

    /**
     * City Daily Digest: Title × City aware with Value Gate & Fallback Ladder.
     *
     * Ladder: city -> metro siblings -> region siblings -> remote -> national title match.
     * Value gate: >= 5 recent jobs in scope OR >= 1 job matching user's job_title_id/category.
     */
    public function cityDailyDigest(User $user): ?DailyNotificationCandidate
    {
        $user->loadMissing(['notificationPreference', 'jobTitle']);
        $preference = $user->notificationPreference;

        if ($preference !== null && $preference->city_digest_enabled === false) {
            return null;
        }

        $inference = $this->cityInference ?? app(CityInferenceService::class);
        $preferredCity = null;
        if (filled($preference?->preferred_city)) {
            $rawPreferred = trim((string) $preference->preferred_city);
            $resolvedPreferred = $inference->resolveRaw($rawPreferred);
            $candidateCity = $resolvedPreferred ?? strtolower($rawPreferred);
            if ($candidateCity !== '' && $candidateCity !== 'other') {
                $preferredCity = $candidateCity;
            }
        }
        if ($preferredCity === null) {
            $inferred = $inference->inferForUser($user);
            if ($inferred !== null && $inferred !== '' && $inferred !== 'other') {
                $preferredCity = $inferred;
            }
        }

        if ($preferredCity === null || $preferredCity === '') {
            return null;
        }

        $cutoff = now()->subHours(self::CITY_DIGEST_WINDOW_HOURS);
        $recentJobs = $this->jobCandidates()->filter(function (JobNews $job) use ($cutoff): bool {
            $anchor = $job->published_at ?? $job->created_at;

            return $anchor === null || $anchor->greaterThanOrEqualTo($cutoff);
        });

        if ($recentJobs->isEmpty()) {
            return null;
        }

        $hasSpecificTitle = $user->jobTitle !== null && ! $user->jobTitle->isOther();
        $userTitleId = $hasSpecificTitle ? (int) $user->job_title_id : null;
        $userCategory = $hasSpecificTitle && $user->jobTitle?->category
            ? strtolower(trim((string) $user->jobTitle->category))
            : null;
        if ($userCategory === 'general') {
            $userCategory = null;
        }

        $roleAr = $hasSpecificTitle ? $user->jobTitle?->name_ar : null;
        $roleEn = $hasSpecificTitle ? $user->jobTitle?->name_en : null;

        $cityLabels = $inference->cityLabels($preferredCity);
        $cityAliases = $inference->equivalentSlugs($preferredCity);

        $matchesUserRole = static function (JobNews $job) use ($userTitleId, $userCategory): bool {
            if ($userTitleId !== null && (int) $job->job_title_id === $userTitleId) {
                return true;
            }
            if ($userCategory !== null && is_string($job->category) && strtolower(trim($job->category)) === $userCategory) {
                return true;
            }

            return false;
        };

        $jobsForSlugs = function (array $slugs) use ($recentJobs, $inference): Collection {
            $expanded = [];
            foreach ($slugs as $slug) {
                foreach ($inference->equivalentSlugs($slug) as $alias) {
                    $expanded[$alias] = true;
                }
            }
            if ($expanded === []) {
                return collect();
            }

            return $recentJobs->filter(function (JobNews $job) use ($expanded, $inference): bool {
                $jobSlugs = $job->getAttribute('city_slugs');
                if (is_string($jobSlugs)) {
                    $decoded = json_decode($jobSlugs, true);
                    $jobSlugs = is_array($decoded) ? $decoded : null;
                }
                if (is_array($jobSlugs) && $jobSlugs !== []) {
                    foreach ($jobSlugs as $js) {
                        $norm = strtolower(trim((string) $js));
                        if (isset($expanded[$norm])) {
                            return true;
                        }
                    }

                    return false;
                }

                // Fallback to legacy `city` column.
                $rawCity = strtolower(trim((string) ($job->city ?? '')));
                if ($rawCity === '') {
                    return false;
                }
                if (isset($expanded[$rawCity])) {
                    return true;
                }
                $resolved = $inference->resolveRaw($rawCity);

                return $resolved !== null && isset($expanded[$resolved]);
            });
        };

        $minJobs = max(1, (int) config('smart_notifications.city_digest_min_jobs', self::CITY_DIGEST_MIN_JOBS));

        // 1. Exact city scope.
        if ($preferredCity !== 'remote') {
            $exactJobs = $jobsForSlugs($cityAliases);
            $exactRoleMatches = $exactJobs->filter($matchesUserRole)->count();
            if ($exactJobs->count() >= $minJobs || $exactRoleMatches >= 1) {
                return $this->buildCityDigestCandidate(
                    scope: 'city',
                    targetSlug: $preferredCity,
                    preferredCity: $preferredCity,
                    cityLabels: $cityLabels,
                    count: $exactJobs->count(),
                    titleMatchCount: $exactRoleMatches,
                    roleAr: $exactRoleMatches > 0 ? $roleAr : null,
                    roleEn: $exactRoleMatches > 0 ? $roleEn : null,
                );
            }

            // 2. Metro siblings scope.
            $metroSiblings = $inference->metroSiblings($preferredCity);
            if ($metroSiblings !== []) {
                $metroJobs = $jobsForSlugs(array_merge($cityAliases, $metroSiblings));
                $metroRoleMatches = $metroJobs->filter($matchesUserRole)->count();
                if ($metroJobs->count() >= $minJobs || $metroRoleMatches >= 1) {
                    $topSibling = $metroSiblings[0];
                    $topSiblingCount = -1;
                    foreach ($metroSiblings as $sibling) {
                        $siblingCount = $jobsForSlugs([$sibling])->count();
                        if ($siblingCount > $topSiblingCount) {
                            $topSiblingCount = $siblingCount;
                            $topSibling = $sibling;
                        }
                    }
                    $siblingLabels = $inference->cityLabels($topSibling);

                    return $this->buildCityDigestCandidate(
                        scope: 'metro',
                        targetSlug: $topSibling,
                        preferredCity: $preferredCity,
                        cityLabels: $cityLabels,
                        count: $metroJobs->count(),
                        titleMatchCount: $metroRoleMatches,
                        roleAr: $metroRoleMatches > 0 ? $roleAr : null,
                        roleEn: $metroRoleMatches > 0 ? $roleEn : null,
                        regionLabelAr: $siblingLabels['ar'],
                        regionLabelEn: $siblingLabels['en'],
                    );
                }
            }

            // 3. Region siblings scope.
            $regionSiblings = $inference->regionSiblings($preferredCity);
            if ($regionSiblings !== []) {
                $regionJobs = $jobsForSlugs(array_merge($cityAliases, $regionSiblings));
                $regionRoleMatches = $regionJobs->filter($matchesUserRole)->count();
                if ($regionJobs->count() >= $minJobs || $regionRoleMatches >= 1) {
                    return $this->buildCityDigestCandidate(
                        scope: 'region',
                        targetSlug: $preferredCity,
                        preferredCity: $preferredCity,
                        cityLabels: $cityLabels,
                        count: $regionJobs->count(),
                        titleMatchCount: $regionRoleMatches,
                        roleAr: $regionRoleMatches > 0 ? $roleAr : null,
                        roleEn: $regionRoleMatches > 0 ? $roleEn : null,
                        regionLabelAr: 'المنطقة',
                        regionLabelEn: 'your region',
                    );
                }
            }
        }

        // 4. Remote jobs scope.
        $remoteJobs = $recentJobs->filter(function (JobNews $job) use ($inference): bool {
            if ((bool) $job->is_remote) {
                return true;
            }
            $jobSlugs = $job->getAttribute('city_slugs');
            if (is_string($jobSlugs)) {
                $decoded = json_decode($jobSlugs, true);
                $jobSlugs = is_array($decoded) ? $decoded : null;
            }
            if (is_array($jobSlugs) && $jobSlugs !== []) {
                foreach ($jobSlugs as $js) {
                    if (strtolower(trim((string) $js)) === 'remote') {
                        return true;
                    }
                }
            }

            $rawCity = trim((string) ($job->city ?? ''));
            if ($rawCity === '') {
                return false;
            }
            if (strtolower($rawCity) === 'remote') {
                return true;
            }

            return $inference->resolveRaw($rawCity) === 'remote';
        });
        $remoteRoleMatches = $remoteJobs->filter($matchesUserRole)->count();
        if ($remoteJobs->count() >= $minJobs || $remoteRoleMatches >= 1) {
            return $this->buildCityDigestCandidate(
                scope: $preferredCity === 'remote' ? 'city' : 'remote',
                targetSlug: 'remote',
                preferredCity: $preferredCity,
                cityLabels: $cityLabels,
                count: $remoteJobs->count(),
                titleMatchCount: $remoteRoleMatches,
                roleAr: $remoteRoleMatches > 0 ? $roleAr : null,
                roleEn: $remoteRoleMatches > 0 ? $roleEn : null,
            );
        }

        // 5. National title-match fallback (only if user has a role/category match).
        if ($userTitleId !== null || $userCategory !== null) {
            $nationalRoleJobs = $recentJobs->filter($matchesUserRole);
            if ($nationalRoleJobs->count() >= 1) {
                return $this->buildCityDigestCandidate(
                    scope: 'national',
                    targetSlug: null,
                    preferredCity: $preferredCity,
                    cityLabels: $cityLabels,
                    count: $nationalRoleJobs->count(),
                    titleMatchCount: $nationalRoleJobs->count(),
                    roleAr: $roleAr,
                    roleEn: $roleEn,
                );
            }
        }

        return null;
    }

    /**
     * @param  array{ar: string, en: string}  $cityLabels
     */
    private function buildCityDigestCandidate(
        string $scope,
        ?string $targetSlug,
        string $preferredCity,
        array $cityLabels,
        int $count,
        int $titleMatchCount,
        ?string $roleAr = null,
        ?string $roleEn = null,
        ?string $regionLabelAr = null,
        ?string $regionLabelEn = null,
    ): DailyNotificationCandidate {
        $actionUrl = $targetSlug !== null ? 'jobs?city='.$targetSlug : 'jobs';

        return new DailyNotificationCandidate(
            ruleKey: 'city_daily_digest',
            templateKey: 'city_daily_digest',
            type: 'jobs',
            actionType: 'screen',
            actionUrl: $actionUrl,
            context: array_filter([
                'scope' => $scope,
                'city' => $targetSlug,
                'preferred_city' => $preferredCity,
                'city_name_ar' => $cityLabels['ar'],
                'city_name_en' => $cityLabels['en'],
                'count' => $count,
                'title_match_count' => $titleMatchCount,
                'role_ar' => $roleAr,
                'role_en' => $roleEn,
                'region_label_ar' => $regionLabelAr,
                'region_label_en' => $regionLabelEn,
                'channel_id' => 'sirati_city_digest',
            ], static fn ($value) => $value !== null),
        );
    }

    private function relevantEducation(User $user): ?DailyNotificationCandidate
    {
        $keywords = $this->interestKeywords($user);

        $items = $this->educationItems();

        if ($items->isEmpty()) {
            return null;
        }

        if ($keywords === []) {
            /** @var EducationContent $item */
            $item = $items->first();

            return $this->educationCandidate($item);
        }

        $minScore = (int) config(
            'smart_notifications.education_match_min_score',
            self::EDUCATION_MATCH_MIN_SCORE,
        );

        $best = null;
        $bestScore = 0;

        foreach ($items as $item) {
            $score = $this->keywordHitScore(
                $keywords,
                (string) $item->title.' '.(string) $item->body.' '.(string) $item->target_role,
            );

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $item;
            }
        }

        if ($best === null || $bestScore < $minScore) {
            return null;
        }

        return $this->educationCandidate($best);
    }

    private function educationCandidate(EducationContent $item): DailyNotificationCandidate
    {
        return new DailyNotificationCandidate(
            ruleKey: 'relevant_education',
            templateKey: 'relevant_education',
            type: 'education',
            actionType: 'screen',
            actionUrl: 'education/'.$item->id,
            context: [
                'education_id' => $item->id,
                'title' => $item->title,
            ],
        );
    }

    private function dailyTip(): DailyNotificationCandidate
    {
        return new DailyNotificationCandidate(
            ruleKey: 'daily_tip',
            templateKey: 'daily_tip',
            type: 'tip',
            actionType: 'screen',
            actionUrl: 'home',
        );
    }

    /**
     * Resolve interest keywords for job/education matching.
     *
     * Order:
     *  1. Titles from recent analyses + generated CVs (behavioural signal)
     *  2. Declared job_title relation (name_ar, name_en, keywords[])
     *  3. job_title_other free text
     *
     * Keywords are grounded in the job_titles taxonomy banks whenever a title
     * maps to a taxonomy row; free-text tokens are a fallback only.
     *
     * @return list<string>
     */
    private function interestKeywords(User $user): array
    {
        $cvTitles = $this->cvDerivedTitles($user);

        if ($cvTitles->isNotEmpty()) {
            return $this->keywordsForFreeTextTitles($cvTitles);
        }

        $user->loadMissing('jobTitle');

        if ($user->jobTitle !== null && ! $user->jobTitle->isOther()) {
            return $this->keywordsFromJobTitle($user->jobTitle);
        }

        if (filled($user->job_title_other)) {
            return $this->normalizeKeywords($this->tokensFromText((string) $user->job_title_other));
        }

        return [];
    }

    /**
     * @return Collection<int, string>
     */
    private function cvDerivedTitles(User $user): Collection
    {
        return $user->cvAnalyses()
            ->orderByDesc('id')
            ->limit(5)
            ->pluck('target_job_title')
            ->merge(
                $user->generatedCvs()->orderByDesc('id')->limit(5)->pluck('target_job_title')
            )
            ->map(fn ($t) => trim((string) $t))
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * Map free-text titles onto taxonomy keyword banks; fall back to tokens.
     *
     * @param  Collection<int, string>  $titles
     * @return list<string>
     */
    private function keywordsForFreeTextTitles(Collection $titles): array
    {
        $taxonomy = $this->jobTitleTaxonomy();

        $keywords = [];

        foreach ($titles as $title) {
            $bestRow = null;
            $bestScore = 0;

            foreach ($taxonomy as $row) {
                $score = $this->titleTaxonomyScore($title, $row);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestRow = $row;
                }
            }

            if ($bestRow !== null && $bestScore >= 1) {
                $keywords = array_merge($keywords, $this->keywordsFromJobTitle($bestRow));
            } else {
                $keywords = array_merge($keywords, $this->tokensFromText($title));
            }
        }

        return $this->normalizeKeywords($keywords);
    }

    private function titleTaxonomyScore(string $title, JobTitle $row): int
    {
        $haystack = mb_strtolower($title);
        $score = 0;

        foreach ([(string) $row->name_en, (string) $row->name_ar] as $name) {
            $name = mb_strtolower(trim($name));
            if ($name === '') {
                continue;
            }
            if ($haystack === $name) {
                $score += 5;
            } elseif (str_contains($haystack, $name) || str_contains($name, $haystack)) {
                $score += 3;
            }
        }

        foreach ($row->keywords ?? [] as $keyword) {
            $keyword = mb_strtolower(trim((string) $keyword));
            if ($keyword !== '' && mb_strlen($keyword) >= 3 && str_contains($haystack, $keyword)) {
                $score += 1;
            }
        }

        return $score;
    }

    /**
     * @return list<string>
     */
    private function keywordsFromJobTitle(JobTitle $title): array
    {
        $parts = array_merge(
            $title->keywords ?? [],
            [$title->name_ar, $title->name_en],
        );

        return $this->normalizeKeywords($parts);
    }

    /**
     * @param  list<string>  $keywords
     */
    private function keywordHitScore(array $keywords, string $haystack): int
    {
        $haystack = mb_strtolower($haystack);
        $score = 0;

        foreach ($keywords as $keyword) {
            if ($keyword !== '' && str_contains($haystack, $keyword)) {
                $score++;
            }
        }

        return $score;
    }

    /**
     * @param  iterable<int, mixed>  $parts
     * @return list<string>
     */
    private function normalizeKeywords(iterable $parts): array
    {
        $out = [];

        foreach ($parts as $part) {
            $value = mb_strtolower(trim((string) $part));
            if ($value === '' || mb_strlen($value) < 2) {
                continue;
            }
            $out[$value] = $value;
        }

        return array_values($out);
    }

    /**
     * @return list<string>
     */
    private function tokensFromText(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_filter(
            $parts,
            fn (string $w): bool => mb_strlen($w) >= 3,
        ));
    }
}
