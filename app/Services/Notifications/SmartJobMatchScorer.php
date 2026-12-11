<?php

namespace App\Services\Notifications;

use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\MobileNotification;
use App\Models\NotificationDecision;
use App\Models\User;
use App\Services\Jobs\JobTaxonomyMatcher;
use Illuminate\Support\Collection;

/**
 * Computes a 0–100 match percentage between a user's profile/CV/analysis signals
 * and a published JobNews item, and enforces cross-channel per-user job deduplication.
 */
class SmartJobMatchScorer
{
    /** @var Collection<int, JobTitle>|null */
    private ?Collection $taxonomyMemo = null;

    /**
     * Batch-scoped cache of normalized user matching profiles keyed by user ID.
     *
     * @var array<int, array{
     *     keywords: list<string>,
     *     job_title_ids: list<int>,
     *     categories: list<string>,
     *     extra_skills: list<string>,
     *     city: ?string
     * }>
     */
    private array $userProfileMemo = [];

    /**
     * Batch-scoped cache of notified JobNews IDs keyed by user ID.
     *
     * @var array<int, array<int, true>>
     */
    private array $notifiedJobIdsMemo = [];

    public function __construct(
        private readonly JobTaxonomyMatcher $taxonomyMatcher,
    ) {}

    public function flushCaches(): void
    {
        $this->taxonomyMemo = null;
        $this->userProfileMemo = [];
        $this->notifiedJobIdsMemo = [];
    }

    public function recordNotifiedJob(int $userId, int $jobId): void
    {
        if (isset($this->notifiedJobIdsMemo[$userId])) {
            $this->notifiedJobIdsMemo[$userId][$jobId] = true;
        }
    }

    /**
     * Canonical deep-link URL that opens the job and triggers one-tap Job Match.
     */
    public function jobActionUrl(int $jobId): string
    {
        return "job-news/{$jobId}?action=match";
    }

    /**
     * Build a normalized matching profile for a user.
     *
     * Precedence for role signals:
     *  1. Titles from recent CvAnalysis + GeneratedCv (behavioural signal)
     *  2. Declared job_title relation (name_ar, name_en, keywords[])
     *  3. job_title_other free text
     *
     * @param  Collection<int, JobTitle>|null  $taxonomy
     * @return array{
     *     keywords: list<string>,
     *     job_title_ids: list<int>,
     *     categories: list<string>,
     *     extra_skills: list<string>,
     *     city: ?string
     * }
     */
    public function buildUserProfile(User $user, ?Collection $taxonomy = null): array
    {
        if ($taxonomy === null && isset($this->userProfileMemo[$user->id])) {
            return $this->userProfileMemo[$user->id];
        }

        $resolvedTaxonomy = $taxonomy ?? $this->taxonomy();
        $recentAnalyses = $user->cvAnalyses()
            ->orderByDesc('id')
            ->limit(5)
            ->get(['target_job_title', 'keywords_found']);
        $recentCvs = $user->generatedCvs()
            ->orderByDesc('id')
            ->limit(5)
            ->get(['target_job_title', 'skills_input']);

        $cvTitles = $recentAnalyses->pluck('target_job_title')
            ->merge($recentCvs->pluck('target_job_title'))
            ->map(fn ($t) => trim((string) $t))
            ->filter()
            ->unique()
            ->values();

        $keywords = [];
        $jobTitleIds = [];
        $categories = [];

        if ($cvTitles->isNotEmpty()) {
            foreach ($cvTitles as $title) {
                $bestRow = $this->bestTaxonomyRowForTitle($title, $resolvedTaxonomy);

                if ($bestRow !== null) {
                    $jobTitleIds[$bestRow->id] = (int) $bestRow->id;
                    if (filled($bestRow->category)) {
                        $categories[(string) $bestRow->category] = (string) $bestRow->category;
                    }
                    $keywords = array_merge($keywords, $this->keywordsFromJobTitle($bestRow));
                } else {
                    $keywords = array_merge($keywords, $this->tokensFromText($title));
                }
            }
        } else {
            $user->loadMissing('jobTitle');

            if ($user->jobTitle !== null && ! $user->jobTitle->isOther()) {
                $jobTitleIds[$user->jobTitle->id] = (int) $user->jobTitle->id;
                if (filled($user->jobTitle->category)) {
                    $categories[(string) $user->jobTitle->category] = (string) $user->jobTitle->category;
                }
                $keywords = $this->keywordsFromJobTitle($user->jobTitle);
            } elseif (filled($user->job_title_other)) {
                $other = (string) $user->job_title_other;
                $bestRow = $this->bestTaxonomyRowForTitle($other, $resolvedTaxonomy);
                if ($bestRow !== null) {
                    $jobTitleIds[$bestRow->id] = (int) $bestRow->id;
                    if (filled($bestRow->category)) {
                        $categories[(string) $bestRow->category] = (string) $bestRow->category;
                    }
                    $keywords = array_merge($this->keywordsFromJobTitle($bestRow), $this->tokensFromText($other));
                } else {
                    $keywords = $this->tokensFromText($other);
                }
            }
        }

        $normalizedKeywords = $this->normalizeKeywords($keywords);
        $keywordLookup = array_fill_keys($normalizedKeywords, true);

        $extraSkills = array_values(array_filter(
            $this->extractUserSkillsFromRecent($recentCvs->first(), $recentAnalyses->first()),
            static fn (string $skill): bool => ! isset($keywordLookup[$skill]),
        ));

        $city = filled($user->location)
            ? $this->taxonomyMatcher->detectCity((string) $user->location)['city']
            : null;

        $profile = [
            'keywords' => $normalizedKeywords,
            'job_title_ids' => array_values($jobTitleIds),
            'categories' => array_values($categories),
            'extra_skills' => $extraSkills,
            'city' => $city,
        ];

        if ($taxonomy === null) {
            $this->userProfileMemo[$user->id] = $profile;
        }

        return $profile;
    }

    /**
     * Score how strongly a JobNews listing matches a user (0–100).
     *
     * @param  array{
     *     keywords: list<string>,
     *     job_title_ids: list<int>,
     *     categories: list<string>,
     *     extra_skills: list<string>,
     *     city: ?string
     * }|null  $profile
     * @param  Collection<int, JobTitle>|null  $taxonomy
     * @return array{
     *     match_percent: int,
     *     keyword_hits: int,
     *     title_hits: int,
     *     taxonomy_match: bool,
     *     category_match: bool,
     *     location_bonus: int
     * }
     */
    public function score(
        User $user,
        JobNews $job,
        ?array $profile = null,
        ?Collection $taxonomy = null,
    ): array {
        $profile ??= $this->buildUserProfile($user, $taxonomy);

        if ($profile['keywords'] === [] && $profile['job_title_ids'] === [] && $profile['categories'] === []) {
            return [
                'match_percent' => 0,
                'keyword_hits' => 0,
                'title_hits' => 0,
                'taxonomy_match' => false,
                'category_match' => false,
                'location_bonus' => 0,
            ];
        }

        $normalizedTitle = $this->taxonomyMatcher->normalizeText((string) $job->title);
        $skillsText = is_array($job->skills_required) ? implode(' ', $job->skills_required) : '';
        $normalizedBody = $this->taxonomyMatcher->normalizeText((string) $job->body.' '.$skillsText);

        $taxonomyMatch = $job->job_title_id !== null
            && in_array((int) $job->job_title_id, $profile['job_title_ids'], true);

        $titleHits = 0;
        $bodyOnlyHits = 0;

        foreach ($profile['keywords'] as $keyword) {
            if ($keyword === '') {
                continue;
            }
            if (str_contains($normalizedTitle, $keyword)) {
                $titleHits++;
            } elseif (str_contains($normalizedBody, $keyword)) {
                $bodyOnlyHits++;
            }
        }

        $keywordHits = $titleHits + $bodyOnlyHits;

        $extraSkillHits = 0;
        if ($profile['extra_skills'] !== []) {
            $combined = $normalizedTitle.' '.$normalizedBody;
            foreach ($profile['extra_skills'] as $skill) {
                if ($skill !== '' && str_contains($combined, $skill)) {
                    $extraSkillHits++;
                }
            }
        }

        // Role & keyword alignment contributes up to 85 points.
        $weightedHits = ($titleHits * 2) + $bodyOnlyHits;
        $denominator = max(3, min(6, count($profile['keywords'])));
        $keywordScore = $profile['keywords'] === []
            ? 0
            : (int) round(85 * min(1.0, $weightedHits / $denominator));

        $jobCategory = is_string($job->category) ? strtolower(trim($job->category)) : '';
        $profileCategories = array_map(
            static fn (string $category): string => strtolower(trim($category)),
            $profile['categories'],
        );
        $categoryMatch = $jobCategory !== ''
            && $jobCategory !== 'general'
            && in_array($jobCategory, $profileCategories, true);

        if ($taxonomyMatch) {
            $taxonomyScore = 65 + min(20, ($titleHits * 12) + ($bodyOnlyHits * 5));
            $roleScore = max($taxonomyScore, $keywordScore);
            if ($categoryMatch) {
                $roleScore = max($roleScore, 75);
            }
        } else {
            $roleScore = $keywordScore;
            if ($categoryMatch) {
                $roleScore = max($roleScore > 0 ? min(85, $roleScore + 5) : 0, 75);
            }
        }

        if ($roleScore > 0 && $extraSkillHits > 0) {
            $roleScore = min(85, $roleScore + min(12, $extraSkillHits * 4));
        }

        // Location / remote alignment bonus (up to +15 points), only when role matches.
        $locationBonus = 0;
        if ($roleScore > 0) {
            $jobCity = filled($job->city)
                ? (string) $job->city
                : $this->taxonomyMatcher->detectCity($job->location, (string) $job->title)['city'];

            if ($profile['city'] !== null && $jobCity !== null && $profile['city'] === $jobCity) {
                $locationBonus = 15;
            } elseif ((bool) $job->is_remote) {
                $locationBonus = 10;
            }
        }

        $matchPercent = max(0, min(100, $roleScore + $locationBonus));

        return [
            'match_percent' => $matchPercent,
            'keyword_hits' => $keywordHits,
            'title_hits' => $titleHits,
            'taxonomy_match' => $taxonomyMatch,
            'category_match' => $categoryMatch,
            'location_bonus' => $locationBonus,
        ];
    }

    /**
     * All JobNews IDs this user has previously been notified about, across both
     * notification_decisions and mobile_notifications.
     *
     * @return array<int, true>
     */
    public function notifiedJobIdsForUser(User $user): array
    {
        if (isset($this->notifiedJobIdsMemo[$user->id])) {
            return $this->notifiedJobIdsMemo[$user->id];
        }

        $ids = [];

        $decisions = NotificationDecision::query()
            ->where('user_id', $user->id)
            ->where(function ($q) use ($user) {
                $q->whereIn('rule_key', ['matching_job', 'smart_job_alert'])
                    ->orWhere('idempotency_key', 'like', "realtime_job:{$user->id}:%")
                    ->orWhere('idempotency_key', 'like', "smart_job:{$user->id}:%");
            })
            ->get(['idempotency_key', 'context']);

        foreach ($decisions as $decision) {
            $ctxJobId = is_array($decision->context) ? ($decision->context['job_id'] ?? null) : null;
            if (is_numeric($ctxJobId)) {
                $ids[(int) $ctxJobId] = true;
            }

            if (is_string($decision->idempotency_key)
                && preg_match('/^(?:realtime_job|smart_job):\d+:(\d+)$/', $decision->idempotency_key, $m) === 1) {
                $ids[(int) $m[1]] = true;
            }
        }

        $actionUrls = MobileNotification::query()
            ->where('user_id', $user->id)
            ->where('action_url', 'like', 'job-news/%')
            ->pluck('action_url');

        foreach ($actionUrls as $url) {
            if (is_string($url) && preg_match('#^job-news/(\d+)(?:\?|$)#', $url, $m) === 1) {
                $ids[(int) $m[1]] = true;
            }
        }

        return $this->notifiedJobIdsMemo[$user->id] = $ids;
    }

    public function hasUserBeenNotifiedForJob(User $user, int $jobId): bool
    {
        $notified = $this->notifiedJobIdsForUser($user);

        return isset($notified[$jobId]);
    }

    /**
     * @return Collection<int, JobTitle>
     */
    private function taxonomy(): Collection
    {
        return $this->taxonomyMemo ??= JobTitle::query()
            ->active()
            ->where('slug', '!=', 'other')
            ->get(['id', 'slug', 'name_ar', 'name_en', 'category', 'keywords']);
    }

    /**
     * @return list<string>
     */
    private function extractUserSkillsFromRecent(?object $latestCv, ?object $latestAnalysis): array
    {
        $raw = [];

        if ($latestCv !== null && filled($latestCv->skills_input)) {
            $raw = array_merge($raw, $this->tokensFromText((string) $latestCv->skills_input));
        }

        if ($latestAnalysis !== null && is_array($latestAnalysis->keywords_found)) {
            foreach ($latestAnalysis->keywords_found as $kw) {
                if (is_string($kw) && trim($kw) !== '') {
                    $raw[] = $kw;
                }
            }
        }

        return $this->normalizeKeywords($raw);
    }

    /**
     * @param  Collection<int, JobTitle>  $taxonomy
     */
    private function bestTaxonomyRowForTitle(string $title, Collection $taxonomy): ?JobTitle
    {
        $bestRow = null;
        $bestScore = 0;

        foreach ($taxonomy as $row) {
            $score = $this->titleTaxonomyScore($title, $row);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRow = $row;
            }
        }

        return $bestScore >= 1 ? $bestRow : null;
    }

    private function titleTaxonomyScore(string $title, JobTitle $row): int
    {
        $haystack = $this->taxonomyMatcher->normalizeText($title);
        $score = 0;

        foreach ([(string) $row->name_en, (string) $row->name_ar] as $name) {
            $name = $this->taxonomyMatcher->normalizeText($name);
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
            $keyword = $this->taxonomyMatcher->normalizeText((string) $keyword);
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
        return $this->normalizeKeywords(array_merge(
            $title->keywords ?? [],
            [$title->name_ar, $title->name_en],
        ));
    }

    /**
     * @param  iterable<int, mixed>  $parts
     * @return list<string>
     */
    private function normalizeKeywords(iterable $parts): array
    {
        $out = [];

        foreach ($parts as $part) {
            $value = $this->taxonomyMatcher->normalizeText((string) $part);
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
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $this->taxonomyMatcher->normalizeText($text)) ?: [];

        return array_values(array_filter(
            $parts,
            static fn (string $w): bool => mb_strlen($w) >= 3,
        ));
    }
}
