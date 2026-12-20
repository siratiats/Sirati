<?php

namespace App\Services\Jobs;

use App\Jobs\EnrichJobNewsWithGeminiJob;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Services\Notifications\SmartJobAlertService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SaudiJobAggregatorService
{
    public function __construct(
        private readonly JobTaxonomyMatcher $matcher,
        private readonly ApplyLinkExtractor $applyLinks,
        private readonly JobPostClassifier $classifier,
        private readonly SmartJobAlertService $smartJobAlerts,
    ) {}

    /** Aggregated posts rarely state a deadline; they retire after this many days. */
    public const AGGREGATED_LIFETIME_DAYS = 21;

    /** Jobs older than this are skipped on ingest and pruned daily by jobs:prune-expired. */
    public const MAX_JOB_AGE_DAYS = 30;

    /** A feed with no successful run for this long is unhealthy. */
    public const STALE_AFTER_HOURS = 12;

    /** Runs in a row that accept no post before a feed is unhealthy (~a day at 3-hourly runs). */
    public const ZERO_ACCEPT_RUNS = 8;

    /** Accepted posts in a run from which "no apply destination at all" means broken extraction. */
    public const APPLY_CHECK_MIN_ACCEPTED = 5;

    /**
     * Curated Saudi Job Sources: direct Saudi employer ATS APIs (Workable,
     * Greenhouse, SmartRecruiters), official publisher APIs (Careerjet, Jooble),
     * and verified high-volume Telegram feeds (direct-apply-only, zero channel links).
     */
    public const SAUDI_FEEDS = [
        // Direct Saudi Employer ATS APIs (free, zero API key, 100% direct apply)
        [
            'source' => 'workable_qiddiya',
            'name' => 'القدية',
            'company' => 'شركة القدية للاستثمار',
            'slug' => 'qiddiya-investment-company-1',
            'type' => 'workable_api',
            'language' => 'en',
        ],
        [
            'source' => 'workable_foodics',
            'name' => 'فودكس',
            'company' => 'فودكس (Foodics)',
            'slug' => 'foodics',
            'type' => 'workable_api',
            'language' => 'en',
        ],
        [
            'source' => 'workable_webook',
            'name' => 'webook',
            'company' => 'webook.com',
            'slug' => 'webook',
            'type' => 'workable_api',
            'language' => 'en',
        ],
        [
            'source' => 'greenhouse_tamara',
            'name' => 'تمارا',
            'company' => 'تمارا (Tamara)',
            'board' => 'tamara',
            'type' => 'greenhouse_api',
            'language' => 'en',
        ],
        [
            'source' => 'smartrecruiters_almosafer',
            'name' => 'المسافر',
            'company' => 'المسافر (Almosafer)',
            'company_id' => 'Almosafer',
            'type' => 'smartrecruiters_api',
            'language' => 'en',
        ],

        // Official Publisher APIs (auto-enabled when credentials are set in .env)
        [
            'source' => 'careerjet_sa',
            'name' => 'Careerjet Saudi Arabia',
            'type' => 'careerjet_api',
            'language' => 'ar',
        ],
        [
            'source' => 'jooble_sa',
            'name' => 'Jooble Saudi Arabia',
            'type' => 'jooble_api',
            'language' => 'en',
        ],

        // High-volume non-competitor Saudi Telegram feeds (direct apply URL/email only)
        [
            'source' => 'telegram_ewdifh',
            'name' => 'أي وظيفة',
            'channel' => 'ewdifh',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_cd4cd',
            'name' => 'وظيفتك علينا',
            'channel' => 'cd4cd',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_jobs4ksa',
            'name' => 'ساحة الوظائف',
            'channel' => 'jobs4ksa',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_wadhefadotcom',
            'name' => 'وظيفة.كوم',
            'channel' => 'wadhefadotcom',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_teleworksjobs',
            'name' => 'وظائف عن بعد',
            'channel' => 'teleworksjobs',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_saudijobs24',
            'name' => 'وظائف السعودية 24',
            'channel' => 'saudijobs24',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_jobmag',
            'name' => 'مجلة وظائف السعودية',
            'channel' => 'jobmag',
            'type' => 'telegram',
            'language' => 'ar',
        ],
        [
            'source' => 'telegram_jobs2ksa',
            'name' => 'وظائف السعودية',
            'channel' => 'jobs2ksa',
            'type' => 'telegram',
            'language' => 'ar',
        ],

        // Remote API (open to Saudi Arabia)
        [
            'source' => 'remotive_remote',
            'name' => 'فرص العمل عن بعد',
            'url' => 'https://remotive.com/api/remote-jobs?limit=25',
            'type' => 'remotive_api',
            'language' => 'en',
        ],
    ];

    /**
     * Return feeds that are active under the current configuration. Optional
     * API-keyed feeds (Careerjet, Jooble) are omitted when their key is unset
     * so health checks never report them as degraded.
     *
     * @param  array<array<string, mixed>>|null  $feeds
     * @return list<array<string, mixed>>
     */
    public function activeFeeds(?array $feeds = null): array
    {
        $list = $feeds ?? self::SAUDI_FEEDS;

        return array_values(array_filter($list, static function (array $feed): bool {
            return match ($feed['type'] ?? 'rss') {
                'careerjet_api' => trim((string) config('services.careerjet.affid', '')) !== '',
                'jooble_api' => trim((string) config('services.jooble.api_key', '')) !== '',
                default => true,
            };
        }));
    }

    /**
     * Run aggregation across configured Saudi job sources.
     *
     * @param array<array<string, mixed>>|null $feeds
     * @return array{fetched: int, created: int, updated: int, errors: array<string>}
     */
    public function aggregateAll(?array $feeds = null): array
    {
        $feeds = $this->activeFeeds($feeds);
        $totalFetched = 0;
        $totalCreated = 0;
        $totalUpdated = 0;
        $errors = [];

        // Reset batch notifications tracking so users only receive max 1 notification per aggregate run
        $this->smartJobAlerts->resetBatch();

        foreach ($feeds as $feed) {
            try {
                $result = $this->aggregateFeed($feed);
                $totalFetched += $result['fetched'];
                $totalCreated += $result['created'];
                $totalUpdated += $result['updated'];
            } catch (\Throwable $e) {
                Log::error('Saudi job aggregator feed failed', [
                    'source' => $feed['source'] ?? 'unknown',
                    'error' => $e->getMessage(),
                ]);
                $this->recordFeedFailure($feed['source'] ?? 'unknown', $e->getMessage());
                $errors[] = "Feed " . ($feed['name'] ?? 'Unknown') . ": {$e->getMessage()}";
            }
        }

        return [
            'fetched' => $totalFetched,
            'created' => $totalCreated,
            'updated' => $totalUpdated,
            'errors' => $errors,
        ];
    }

    /**
     * Route feed ingestion based on adapter type.
     */
    public function aggregateFeed(array $feed): array
    {
        return match ($feed['type'] ?? 'rss') {
            'telegram' => $this->aggregateTelegramFeed($feed),
            'workable_api' => $this->aggregateWorkableApi($feed),
            'greenhouse_api' => $this->aggregateGreenhouseApi($feed),
            'smartrecruiters_api' => $this->aggregateSmartRecruitersApi($feed),
            'careerjet_api' => $this->aggregateCareerjetApi($feed),
            'jooble_api' => $this->aggregateJoobleApi($feed),
            'remotive_api' => $this->aggregateRemotiveApi($feed),
            default => $this->aggregateRssFeed($feed),
        };
    }

    /**
     * Ingest live opportunities from a public Telegram channel.
     */
    public function aggregateTelegramFeed(array $feed): array
    {
        $channel = $feed['channel'] ?? basename($feed['url'] ?? '');
        $url = $feed['url'] ?? "https://t.me/s/{$channel}";

        $response = Http::timeout(25)
            ->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ])
            ->get($url);

        if (! $response->successful()) {
            // Failure recording is centralised in aggregateAll()'s catch to
            // avoid double-incrementing consecutive_failures (SIRATI-96).
            throw new \RuntimeException("HTTP {$response->status()} while fetching Telegram channel {$url}");
        }

        $html = $response->body();
        if (trim($html) === '') {
            $this->recordFeedWarning($feed['source'], "Empty HTML body received from Telegram channel {$channel}");
            return ['fetched' => 0, 'created' => 0, 'updated' => 0];
        }

        $parts = explode('<div class="tgme_widget_message_wrap', $html);
        array_shift($parts); // Remove HTML preamble

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        foreach ($parts as $part) {
            if (! preg_match('/data-post="([^"]+)"/', $part, $pm)) {
                continue;
            }
            $postSlug = $pm[1]; // e.g. "jobmag/124146"
            $externalId = (string) (explode('/', $postSlug)[1] ?? $postSlug);

            if (! preg_match('/<div class="tgme_widget_message_text(?![^"]*js-message_reply_text)[^"]*"[^>]*>(.*?)<\/div>/s', $part, $tm)) {
                continue;
            }

            $rawText = $tm[1];
            $fullText = trim(html_entity_decode(strip_tags(str_replace(['<br/>', '<br>', '<br />'], "\n", $rawText)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $cleanText = $this->applyLinks->stripPromoFooter($fullText);
            if (mb_strlen($cleanText) < 15) {
                continue;
            }

            $fetched++;

            // Only links inside the message text count (the wrapper also holds
            // the channel's own avatar link). No link or email means no apply
            // action; the Telegram post is kept as the source `url` only.
            $apply = $this->applyLinks->fromMessageHtml($rawText);

            // Direct-apply-only policy: Telegram posts without an actual employer
            // apply URL or email are rejected — never fall back to a t.me link.
            // If an existing stored row already holds a verified apply destination,
            // keep it intact rather than retiring it on a link-less refetch.
            if ($apply['url'] === null && $apply['email'] === null) {
                $existingHasApply = JobNews::query()
                    ->where('external_source', $feed['source'])
                    ->where('external_id', $externalId)
                    ->where(fn ($q) => $q->whereNotNull('apply_url')->orWhereNotNull('apply_email'))
                    ->exists();
                if (! $existingHasApply) {
                    $rejected['no_direct_apply'] = ($rejected['no_direct_apply'] ?? 0) + 1;
                    $this->retireRejected($feed['source'], $externalId);
                }
                continue;
            }

            // Image-only headers, near-empty posts, courses and admissions are
            // not stored at all.
            $hasMedia = (bool) preg_match('/tgme_widget_message_(?:photo|video|document|grouped)/', $part);
            $reason = $this->classifier->rejectionReason($cleanText, $apply, $hasMedia);
            if ($reason !== null) {
                $rejected[$reason] = ($rejected[$reason] ?? 0) + 1;
                $this->retireRejected($feed['source'], $externalId);
                continue;
            }

            // Published timestamp
            $pubDate = now();
            if (preg_match('/<time[^>]*datetime="([^"]+)"/', $part, $dm)) {
                $pubDate = $this->parsePublishedAt($dm[1]);
            }

            $title = $this->classifier->titleFrom($cleanText);
            if (! $this->classifier->isValidTitle($title)) {
                $rejected[JobPostClassifier::REJECT_NO_TITLE] = ($rejected[JobPostClassifier::REJECT_NO_TITLE] ?? 0) + 1;
                $this->retireRejected($feed['source'], $externalId);
                continue;
            }

            // Unknown employer stays unknown: only an explicit "شركة/مجموعة/…" name counts.
            $company = $this->extractCompany($cleanText, strict: true);
            $location = $this->extractLocation($cleanText);
            $match = $this->matcher->match($title, $cleanText, $location);
            $displayBody = $this->applyLinks->sanitizeBodyForDisplay($cleanText);

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$displayBody),
                'title' => Str::limit($title, 180, ''),
                'company' => $company !== null ? Str::limit($company, 160, '') : null,
                'location' => Str::limit($location ?: 'المملكة العربية السعودية', 160, ''),
                'body' => $displayBody !== '' ? $displayBody : $title,
                'url' => $apply['url'],
                'apply_url' => $apply['url'],
                'apply_email' => $apply['email'],
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(self::AGGREGATED_LIFETIME_DAYS)->toDateString(),
                'is_published' => true,
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => $externalId,
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => $match['city'],
                'is_remote' => $match['is_remote'],
            ];

            $status = $this->persistAggregatedJob($jobData);
            if (($status === 'created' || $status === 'updated') && ($jobData['apply_url'] !== null || $jobData['apply_email'] !== null)) {
                $withApply++;
            }

            match ($status) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        if ($fetched === 0) {
            $this->recordFeedWarning($feed['source'], "Channel @{$channel} returned 0 parseable job posts");
        } else {
            $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);
        }

        return [
            'fetched' => $fetched,
            'created' => $created,
            'updated' => $updated,
            'rejected' => $rejected,
        ];
    }

    /**
     * Ingest direct employer jobs from a public Workable board (e.g. Qiddiya, Foodics, webook).
     */
    public function aggregateWorkableApi(array $feed): array
    {
        $slug = trim((string) ($feed['slug'] ?? ''));
        if ($slug === '') {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $url = "https://apply.workable.com/api/v3/accounts/{$slug}/jobs";
        $response = Http::timeout(25)
            ->acceptJson()
            ->post($url, ['query' => '', 'location' => [], 'department' => [], 'worktype' => [], 'remote' => []]);

        if (! $response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} while fetching Workable board {$slug}");
        }

        $results = $response->json('results');
        if (! is_array($results)) {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        foreach (array_slice($results, 0, 80) as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $shortcode = trim((string) ($item['shortcode'] ?? ''));
            if ($title === '' || $shortcode === '') {
                continue;
            }

            $fetched++;
            $loc = is_array($item['location'] ?? null) ? $item['location'] : [];
            $country = trim((string) ($loc['country'] ?? ''));
            $city = trim((string) ($loc['city'] ?? ''));
            $isRemote = (bool) ($item['remote'] ?? false);

            if ($country !== '' && ! $this->isSaudiLocation($country.' '.$city) && ! $isRemote) {
                $rejected['non_saudi'] = ($rejected['non_saudi'] ?? 0) + 1;
                continue;
            }

            $applyUrl = "https://apply.workable.com/{$slug}/j/{$shortcode}/";
            $department = is_array($item['department'] ?? null) ? implode(' · ', array_filter($item['department'])) : trim((string) ($item['department'] ?? ''));
            $locationLabel = trim(implode(', ', array_filter([$city, $country]))) ?: 'المملكة العربية السعودية';
            $summary = trim(implode("\n", array_filter([
                $title,
                $department !== '' ? "القسم: {$department}" : null,
                "الموقع: {$locationLabel}",
            ])));

            $pubDate = $this->parsePublishedAt($item['published'] ?? null);
            if ($this->isTooOld($pubDate)) {
                $rejected['expired'] = ($rejected['expired'] ?? 0) + 1;
                continue;
            }
            $match = $this->matcher->match($title, $summary, $locationLabel);
            $cleanBody = $this->applyLinks->sanitizeBodyForDisplay($summary);

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$cleanBody),
                'title' => Str::limit($title, 180, ''),
                'company' => Str::limit((string) ($feed['company'] ?? $feed['name'] ?? $slug), 160, ''),
                'location' => Str::limit($locationLabel, 160, ''),
                'body' => $cleanBody !== '' ? $cleanBody : $title,
                'url' => $applyUrl,
                'apply_url' => $applyUrl,
                'apply_email' => null,
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                'is_published' => true,
                'is_verified' => true,
                'source_type' => 'enterprise',
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => $shortcode,
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => $match['city'],
                'is_remote' => $isRemote || $match['is_remote'],
            ];

            $withApply++;
            match ($this->persistAggregatedJob($jobData)) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);

        return ['fetched' => $fetched, 'created' => $created, 'updated' => $updated, 'rejected' => $rejected];
    }

    /**
     * Ingest direct employer jobs from a public Greenhouse board (e.g. Tamara).
     */
    public function aggregateGreenhouseApi(array $feed): array
    {
        $board = trim((string) ($feed['board'] ?? ''));
        if ($board === '') {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $url = "https://boards-api.greenhouse.io/v1/boards/{$board}/jobs?content=true";
        $response = Http::timeout(25)->acceptJson()->get($url);
        if (! $response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} while fetching Greenhouse board {$board}");
        }

        $jobs = $response->json('jobs');
        if (! is_array($jobs)) {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        foreach (array_slice($jobs, 0, 80) as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $applyUrl = trim((string) ($item['absolute_url'] ?? ''));
            if ($title === '' || ! $this->applyLinks->isAllowedApplyUrl($applyUrl)) {
                continue;
            }

            $fetched++;
            $locationName = trim((string) ($item['location']['name'] ?? ''));
            if ($locationName !== '' && ! $this->isSaudiLocation($locationName) && stripos($locationName, 'remote') === false) {
                $rejected['non_saudi'] = ($rejected['non_saudi'] ?? 0) + 1;
                continue;
            }

            $markdown = $this->applyLinks->htmlToMarkdown((string) ($item['content'] ?? ''));
            $cleanBody = Str::limit($this->applyLinks->sanitizeBodyForDisplay($markdown), 3000, '');
            $pubDate = $this->parsePublishedAt($item['updated_at'] ?? null);
            if ($this->isTooOld($pubDate)) {
                $rejected['expired'] = ($rejected['expired'] ?? 0) + 1;
                continue;
            }
            $match = $this->matcher->match($title, $cleanBody, $locationName ?: 'Saudi Arabia');

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$cleanBody),
                'title' => Str::limit($title, 180, ''),
                'company' => Str::limit((string) ($feed['company'] ?? $feed['name'] ?? $board), 160, ''),
                'location' => Str::limit($locationName ?: 'المملكة العربية السعودية', 160, ''),
                'body' => $cleanBody !== '' ? $cleanBody : $title,
                'url' => $applyUrl,
                'apply_url' => $applyUrl,
                'apply_email' => null,
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                'is_published' => true,
                'is_verified' => true,
                'source_type' => 'enterprise',
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => (string) ($item['id'] ?? md5($applyUrl)),
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => $match['city'],
                'is_remote' => $match['is_remote'] || str_contains(mb_strtolower($locationName), 'remote'),
            ];

            $withApply++;
            match ($this->persistAggregatedJob($jobData)) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);

        return ['fetched' => $fetched, 'created' => $created, 'updated' => $updated, 'rejected' => $rejected];
    }

    /**
     * Ingest direct employer jobs from a public SmartRecruiters feed (e.g. Almosafer).
     */
    public function aggregateSmartRecruitersApi(array $feed): array
    {
        $companyId = trim((string) ($feed['company_id'] ?? ''));
        if ($companyId === '') {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $url = "https://api.smartrecruiters.com/v1/companies/{$companyId}/postings?limit=50";
        $response = Http::timeout(25)->acceptJson()->get($url);
        if (! $response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} while fetching SmartRecruiters {$companyId}");
        }

        $content = $response->json('content');
        if (! is_array($content)) {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        foreach ($content as $item) {
            $title = trim((string) ($item['name'] ?? ''));
            $id = trim((string) ($item['id'] ?? ''));
            if ($title === '' || $id === '') {
                continue;
            }

            $fetched++;
            $loc = is_array($item['location'] ?? null) ? $item['location'] : [];
            $country = strtolower(trim((string) ($loc['country'] ?? '')));
            $city = trim((string) ($loc['city'] ?? ''));
            $isRemote = (bool) ($loc['remote'] ?? false);

            if ($country !== '' && $country !== 'sa' && ! $this->isSaudiLocation($country.' '.$city) && ! $isRemote) {
                $rejected['non_saudi'] = ($rejected['non_saudi'] ?? 0) + 1;
                continue;
            }

            $applyUrl = "https://jobs.smartrecruiters.com/{$companyId}/{$id}";
            $locationLabel = trim(implode(', ', array_filter([$city, strtoupper($country) === 'SA' ? 'Saudi Arabia' : $country]))) ?: 'المملكة العربية السعودية';
            $dept = trim((string) ($item['department']['label'] ?? ''));
            $summary = trim(implode("\n", array_filter([$title, $dept !== '' ? "القسم: {$dept}" : null, "الموقع: {$locationLabel}"])));
            $pubDate = $this->parsePublishedAt($item['releasedDate'] ?? null);
            if ($this->isTooOld($pubDate)) {
                $rejected['expired'] = ($rejected['expired'] ?? 0) + 1;
                continue;
            }
            $match = $this->matcher->match($title, $summary, $locationLabel);

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$summary),
                'title' => Str::limit($title, 180, ''),
                'company' => Str::limit((string) ($feed['company'] ?? $feed['name'] ?? $companyId), 160, ''),
                'location' => Str::limit($locationLabel, 160, ''),
                'body' => $this->applyLinks->sanitizeBodyForDisplay($summary) ?: $title,
                'url' => $applyUrl,
                'apply_url' => $applyUrl,
                'apply_email' => null,
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                'is_published' => true,
                'is_verified' => true,
                'source_type' => 'enterprise',
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => $id,
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => $match['city'],
                'is_remote' => $isRemote || $match['is_remote'],
            ];

            $withApply++;
            match ($this->persistAggregatedJob($jobData)) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);

        return ['fetched' => $fetched, 'created' => $created, 'updated' => $updated, 'rejected' => $rejected];
    }

    /**
     * Ingest Saudi jobs from Careerjet Publisher API (active when CAREERJET_AFFID is set).
     */
    public function aggregateCareerjetApi(array $feed): array
    {
        $affid = trim((string) config('services.careerjet.affid', ''));
        if ($affid === '') {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $response = Http::timeout(25)->acceptJson()->get('https://public.api.careerjet.net/search', [
            'locale_code' => 'ar_SA',
            'location' => 'Saudi Arabia',
            'affid' => $affid,
            'user_ip' => '127.0.0.1',
            'user_agent' => 'Sirati-Job-Bot/1.0 (+https://siratie.com)',
            'pagesize' => 50,
            'sort' => 'date',
        ]);

        if (! $response->successful()) {
            throw new \RuntimeException("HTTP {$response->status()} while fetching Careerjet API");
        }

        $jobs = $response->json('jobs');
        if (! is_array($jobs)) {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        foreach ($jobs as $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $applyUrl = trim((string) ($item['url'] ?? ''));
            if ($title === '' || ! $this->applyLinks->isAllowedApplyUrl($applyUrl)) {
                continue;
            }

            $fetched++;
            $company = trim((string) ($item['company'] ?? ''));
            $location = trim((string) ($item['locations'] ?? 'المملكة العربية السعودية'));
            $markdown = $this->applyLinks->htmlToMarkdown((string) ($item['description'] ?? ''));
            $cleanBody = Str::limit($this->applyLinks->sanitizeBodyForDisplay($markdown), 3000, '');
            $pubDate = $this->parsePublishedAt($item['date'] ?? null);
            if ($this->isTooOld($pubDate)) {
                $rejected['expired'] = ($rejected['expired'] ?? 0) + 1;
                continue;
            }
            $match = $this->matcher->match($title, $cleanBody, $location);

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$cleanBody),
                'title' => Str::limit($title, 180, ''),
                'company' => $company !== '' ? Str::limit($company, 160, '') : null,
                'location' => Str::limit($location, 160, ''),
                'body' => $cleanBody !== '' ? $cleanBody : $title,
                'url' => $applyUrl,
                'apply_url' => $applyUrl,
                'apply_email' => null,
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                'is_published' => true,
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => md5($applyUrl),
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => $match['city'],
                'is_remote' => $match['is_remote'],
            ];

            $withApply++;
            match ($this->persistAggregatedJob($jobData)) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);

        return ['fetched' => $fetched, 'created' => $created, 'updated' => $updated, 'rejected' => $rejected];
    }

    /**
     * Ingest Saudi jobs from Jooble API (active when JOOBLE_API_KEY is set).
     */
    public function aggregateJoobleApi(array $feed): array
    {
        $apiKey = trim((string) config('services.jooble.api_key', ''));
        if ($apiKey === '') {
            return ['fetched' => 0, 'created' => 0, 'updated' => 0, 'rejected' => []];
        }

        $cities = ['Riyadh, Saudi Arabia', 'Jeddah, Saudi Arabia', 'Dammam, Saudi Arabia'];
        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        try {
            $successfulCalls = 0;
            foreach ($cities as $cityQuery) {
                $response = Http::timeout(25)
                    ->acceptJson()
                    ->post("https://jooble.org/api/{$apiKey}", [
                        'keywords' => '',
                        'location' => $cityQuery,
                        'page' => 1,
                    ]);

                if (! $response->successful()) {
                    continue;
                }

                $successfulCalls++;
                $jobs = $response->json('jobs');
                if (! is_array($jobs)) {
                    continue;
                }

                foreach (array_slice($jobs, 0, 25) as $item) {
                    $title = trim((string) ($item['title'] ?? ''));
                    $applyUrl = trim((string) ($item['link'] ?? ''));
                    if ($title === '' || ! $this->applyLinks->isAllowedApplyUrl($applyUrl)) {
                        continue;
                    }

                    $fetched++;
                    $company = trim((string) ($item['company'] ?? ''));
                    $location = trim((string) ($item['location'] ?? $cityQuery));
                    $markdown = $this->applyLinks->htmlToMarkdown((string) ($item['snippet'] ?? ''));
                    $cleanBody = Str::limit($this->applyLinks->sanitizeBodyForDisplay($markdown), 3000, '');
                    $pubDate = $this->parsePublishedAt($item['updated'] ?? null);
                    if ($this->isTooOld($pubDate)) {
                        $rejected['expired'] = ($rejected['expired'] ?? 0) + 1;
                        continue;
                    }
                    $match = $this->matcher->match($title, $cleanBody, $location);

                    $jobData = [
                        'language' => $this->classifier->languageOf($title."\n".$cleanBody),
                        'title' => Str::limit($title, 180, ''),
                        'company' => $company !== '' ? Str::limit($company, 160, '') : null,
                        'location' => Str::limit($location, 160, ''),
                        'body' => $cleanBody !== '' ? $cleanBody : $title,
                        'url' => $applyUrl,
                        'apply_url' => $applyUrl,
                        'apply_email' => null,
                        'published_at' => $pubDate,
                        'valid_from' => $pubDate->toDateString(),
                        'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                        'is_published' => true,
                        'source' => 'direct',
                        'external_source' => $feed['source'],
                        'external_id' => (string) ($item['id'] ?? md5($applyUrl)),
                        'job_title_id' => $match['job_title_id'],
                        'category' => $match['category'],
                        'city' => $match['city'],
                        'is_remote' => $match['is_remote'],
                    ];

                    $withApply++;
                    match ($this->persistAggregatedJob($jobData)) {
                        'created' => $created++,
                        'updated' => $updated++,
                        default => null,
                    };
                }
            }

            if ($successfulCalls === 0) {
                throw new \RuntimeException('Jooble API: every request failed (no successful HTTP response).');
            }
        } catch (\Throwable $e) {
            $sanitized = $this->redactSecret($e->getMessage(), $apiKey);
            throw new \RuntimeException(
                $sanitized !== '' ? $sanitized : 'Jooble API request failed.',
                (int) $e->getCode(),
            );
        }

        $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);

        return ['fetched' => $fetched, 'created' => $created, 'updated' => $updated, 'rejected' => $rejected];
    }

    private function parsePublishedAt(mixed $value): Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return now();
        }

        try {
            $parsed = Carbon::parse((string) $value);
            return $parsed->gt(now()->addDay()) ? now() : $parsed;
        } catch (\Throwable) {
            return now();
        }
    }

    private function isTooOld(Carbon $pubDate): bool
    {
        return $pubDate->lt(now()->subDays(self::MAX_JOB_AGE_DAYS));
    }

    private function isSaudiLocation(string $location): bool
    {
        return (bool) preg_match('/saudi|ksa|riyadh|jeddah|dammam|khobar|dhahran|makkah|mecca|madinah|medina|neom|qiddiya|jubail|yanbu|abha|tabuk|taif|السعودية|الرياض|جدة|الدمام|الخبر|مكة|المدينة|نيوم|القدية/iu', $location);
    }

    /**
     * Ingest remote opportunities from Remotive API.
     */
    public function aggregateRemotiveApi(array $feed): array
    {
        $url = $feed['url'] ?? 'https://remotive.com/api/remote-jobs?limit=25';

        $response = Http::timeout(25)
            ->withHeaders([
                'User-Agent' => 'Sirati-Job-Bot/1.0 (+https://siratie.com)',
                'Accept' => 'application/json',
            ])
            ->get($url);

        if (! $response->successful()) {
            // Failure recording is centralised in aggregateAll()'s catch (SIRATI-96).
            throw new \RuntimeException("HTTP {$response->status()} while fetching Remotive API {$url}");
        }

        $data = $response->json();
        if (! is_array($data['jobs'] ?? null)) {
            $this->recordFeedWarning($feed['source'], 'Remotive API response has no jobs list (format changed?)');

            return ['fetched' => 0, 'created' => 0, 'updated' => 0];
        }
        $jobs = $data['jobs'];

        $fetched = 0;
        $created = 0;
        $updated = 0;
        $rejected = [];
        $withApply = 0;

        foreach ($jobs as $item) {
            $title = trim($item['title'] ?? '');
            if ($title === '') {
                continue;
            }

            $fetched++;
            $externalId = (string) ($item['id'] ?? md5($title));

            // Most remote jobs are open only to residents of other regions.
            $requiredLocation = trim((string) ($item['candidate_required_location'] ?? ''));
            if (! $this->classifier->remoteOpenToSaudi($requiredLocation)) {
                $rejected['closed_to_saudi'] = ($rejected['closed_to_saudi'] ?? 0) + 1;
                $this->retireRejected($feed['source'], $externalId);
                continue;
            }

            $company = trim((string) ($item['company_name'] ?? ''));
            $markdown = $this->applyLinks->htmlToMarkdown((string) ($item['description'] ?? ''));
            $cleanDesc = Str::limit($this->applyLinks->sanitizeBodyForDisplay($markdown), 3000, '');
            $urlLink = trim((string) ($item['url'] ?? ''));
            $pubDate = $this->parsePublishedAt($item['publication_date'] ?? null);
            if ($this->isTooOld($pubDate)) {
                $rejected['expired'] = ($rejected['expired'] ?? 0) + 1;
                continue;
            }

            $match = $this->matcher->match($title, $cleanDesc !== '' ? $cleanDesc : $markdown, 'remote');
            $directUrl = $this->applyLinks->isAllowedApplyUrl($urlLink) ? $urlLink : null;

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$cleanDesc),
                'title' => Str::limit($title, 180, ''),
                'company' => $company !== '' ? Str::limit($company, 160, '') : null,
                'location' => Str::limit('عن بُعد ('.$requiredLocation.')', 160, ''),
                'body' => $cleanDesc !== '' ? $cleanDesc : $title,
                'url' => $directUrl,
                'apply_url' => $directUrl,
                'apply_email' => null,
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                'is_published' => true,
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => $externalId,
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => null,
                'is_remote' => true,
            ];

            $status = $this->persistAggregatedJob($jobData);
            if (($status === 'created' || $status === 'updated') && ($jobData['apply_url'] !== null || $jobData['apply_email'] !== null)) {
                $withApply++;
            }

            match ($status) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        if ($fetched === 0) {
            $this->recordFeedWarning($feed['source'], 'Remotive API returned 0 job posts');
        } else {
            $this->recordFeedRun($feed['source'], $fetched, $rejected, $withApply);
        }

        return [
            'fetched' => $fetched,
            'created' => $created,
            'updated' => $updated,
            'rejected' => $rejected,
        ];
    }


    /**
     * Ingest a single RSS/XML feed.
     */
    public function aggregateRssFeed(array $feed): array
    {
        $response = Http::timeout(25)
            ->withHeaders(['User-Agent' => 'Sirati-Job-Bot/1.0 (+https://siratie.com)'])
            ->get($feed['url']);

        if (! $response->successful()) {
            // Failure recording is centralised in aggregateAll()'s catch (SIRATI-96).
            throw new \RuntimeException("HTTP {$response->status()} while fetching {$feed['url']}");
        }

        $xmlString = $response->body();
        if (trim($xmlString) === '') {
            $this->recordFeedWarning($feed['source'], 'Empty XML body received');
            return ['fetched' => 0, 'created' => 0, 'updated' => 0];
        }

        $xml = @simplexml_load_string($xmlString, 'SimpleXMLElement', LIBXML_NOCDATA);
        if ($xml === false || ! isset($xml->channel->item)) {
            $this->recordFeedWarning($feed['source'], 'Invalid RSS XML structure');
            return ['fetched' => 0, 'created' => 0, 'updated' => 0];
        }

        $fetched = 0;
        $created = 0;
        $updated = 0;

        foreach ($xml->channel->item as $item) {
            $fetched++;
            $title = trim((string) $item->title);
            $link = trim((string) $item->link);
            $markdown = $this->applyLinks->htmlToMarkdown((string) $item->description);
            $cleanDesc = Str::limit($this->applyLinks->sanitizeBodyForDisplay($markdown), 3000, '');
            $pubDate = $this->parsePublishedAt((string) $item->pubDate);
            $guid = ! empty($item->guid) ? trim((string) $item->guid) : md5($link ?: $title);

            if ($title === '') continue;

            $company = $this->extractCompany($title);
            $location = $this->extractLocation($title.' '.$cleanDesc);

            $match = $this->matcher->match($title, $cleanDesc !== '' ? $cleanDesc : $markdown, $location);
            $directUrl = $this->applyLinks->isAllowedApplyUrl($link) ? $link : null;

            $jobData = [
                'language' => $this->classifier->languageOf($title."\n".$cleanDesc),
                'title' => Str::limit($title, 180, ''),
                'company' => $company !== null ? Str::limit($company, 160, '') : null,
                'location' => Str::limit($location ?: 'المملكة العربية السعودية', 160, ''),
                'body' => $cleanDesc !== '' ? $cleanDesc : $title,
                'url' => $directUrl,
                'apply_url' => $directUrl,
                'apply_email' => null,
                'published_at' => $pubDate,
                'valid_from' => $pubDate->toDateString(),
                'valid_until' => $pubDate->copy()->addDays(30)->toDateString(),
                'is_published' => true,
                'source' => 'direct',
                'external_source' => $feed['source'],
                'external_id' => $guid,
                'job_title_id' => $match['job_title_id'],
                'category' => $match['category'],
                'city' => $match['city'],
                'is_remote' => $match['is_remote'],
            ];

            match ($this->persistAggregatedJob($jobData)) {
                'created' => $created++,
                'updated' => $updated++,
                default => null,
            };
        }

        if ($fetched === 0) {
            $this->recordFeedWarning($feed['source'], 'RSS feed contained 0 items');
        } else {
            $this->recordFeedSuccess($feed['source'], $fetched);
        }

        return [
            'fetched' => $fetched,
            'created' => $created,
            'updated' => $updated,
        ];
    }

    /**
     * Store one aggregated post. The same vacancy reposted by another source
     * (same fingerprint, still active) is not stored again; if the repost has
     * an apply destination the original lacks, the original gains it. A
     * re-fetch never replaces a stored apply destination with a missing one.
     *
     * @param  array<string, mixed>  $jobData
     * @return 'created'|'updated'|'duplicate'
     */
    private function persistAggregatedJob(array $jobData): string
    {
        $hasApply = $jobData['apply_url'] !== null || $jobData['apply_email'] !== null;

        $existing = JobNews::query()
            ->where('external_source', $jobData['external_source'])
            ->where('external_id', $jobData['external_id'])
            ->first();

        $incomingTitle = (string) ($jobData['title'] ?? '');
        $incomingTitleValid = $this->classifier->isValidTitle($incomingTitle);

        // Never publish a brand-new job whose title is empty, purely numeric, or a date.
        if ($existing === null && ! $incomingTitleValid) {
            return 'rejected';
        }

        // A re-fetch never downgrades the destination, never re-publishes a post
        // Gemini rejected as non-job, and never overwrites Gemini-enriched fields
        // with raw scraped text.
        if ($existing !== null) {
            if ($existing->ai_enriched_at !== null && ! $existing->is_published) {
                return 'rejected';
            }

            if ($existing->ai_enriched_at !== null) {
                foreach (['title', 'body', 'company', 'location', 'city', 'category', 'job_title_id', 'language'] as $preservedField) {
                    if ($existing->{$preservedField} !== null && $existing->{$preservedField} !== '') {
                        $jobData[$preservedField] = $existing->{$preservedField};
                    }
                }
                if ($existing->is_remote) {
                    $jobData['is_remote'] = true;
                }
            } elseif (! $incomingTitleValid && $this->classifier->isValidTitle((string) $existing->title)) {
                $jobData['title'] = $existing->title;
            }
            if ($jobData['apply_url'] === null && $existing->apply_url !== null) {
                $jobData['apply_url'] = $existing->apply_url;
            }
            if (! $hasApply && $existing->apply_email !== null) {
                $jobData['apply_email'] = $existing->apply_email;
            }
        }

        $jobData['fingerprint'] = JobNews::fingerprintFor(
            $jobData['title'],
            $jobData['company'],
            $jobData['city'],
            $jobData['apply_url'] ?? $jobData['apply_email'],
        );
        $hasApply = $jobData['apply_url'] !== null || $jobData['apply_email'] !== null;

        if ($existing === null && $jobData['fingerprint'] !== null) {
            $candidates = JobNews::query()
                ->active()
                ->where('fingerprint', $jobData['fingerprint'])
                ->orderBy('id')
                ->get();

            // Different apply destinations mean different vacancies (e.g. two
            // requisitions with the same title): never merge those. Every active
            // row sharing the fingerprint is checked, not just the oldest.
            $newDestination = $jobData['apply_url'] ?? $jobData['apply_email'];
            $original = $candidates->first(function (JobNews $candidate) use ($newDestination) {
                $candidateDestination = $candidate->apply_url ?? $candidate->apply_email;

                return ! ($candidateDestination !== null && $newDestination !== null
                    && JobNews::normalizeDestination($candidateDestination) !== JobNews::normalizeDestination($newDestination));
            });

            if ($original !== null) {
                if ($hasApply && $original->apply_url === null && $original->apply_email === null) {
                    $original->forceFill([
                        'apply_url' => $jobData['apply_url'],
                        'apply_email' => $jobData['apply_email'],
                    ])->save();
                }

                return 'duplicate';
            }
        }

        if ($existing !== null) {
            $existing->fill($jobData)->save();

            return 'updated';
        }

        $job = JobNews::query()->create($jobData);
        $enricher = app(GeminiJobEnricherService::class);
        if ($enricher->isConfigured() && $enricher->hasDailyBudget() && $enricher->shouldEnrich($job)) {
            EnrichJobNewsWithGeminiJob::dispatch($job->id);
        } else {
            $this->notifyInterestedCandidates($job);
        }

        return 'created';
    }

    /**
     * Dispatch smart job alerts safely to high-match candidates via SmartJobAlertService.
     */
    public function notifyInterestedCandidates(JobNews $job): void
    {
        $this->smartJobAlerts->notifyForJob($job);
    }

    /**
     * A run that parsed posts. The fetch itself succeeded; what it yielded is
     * tracked apart from fetch failures:
     * - every post rejected: a quiet day of courses is normal, so only a
     *   streak of ZERO_ACCEPT_RUNS such runs (about a day) is unhealthy;
     * - posts accepted but none with an apply link or email: extraction is
     *   likely broken (markup change), unhealthy at once.
     *
     * @param  array<string, int>  $rejected
     */
    public function recordFeedRun(string $source, int $fetched, array $rejected, int $withApply): void
    {
        $accepted = $fetched - array_sum($rejected);
        $ttl = now()->addDays(7);
        Cache::put("job_feed:{$source}:last_accepted_count", $accepted, $ttl);
        Cache::put("job_feed:{$source}:last_rejections", $rejected, $ttl);
        Cache::put("job_feed:{$source}:last_with_apply_count", $withApply, $ttl);
        $this->recordFeedSuccess($source, $fetched);

        $issue = null;
        if ($accepted <= 0) {
            $streak = (int) Cache::get("job_feed:{$source}:consecutive_zero_accepts", 0) + 1;
            Cache::put("job_feed:{$source}:consecutive_zero_accepts", $streak, $ttl);
            $reasons = collect($rejected)->map(fn (int $n, string $r): string => "{$r}={$n}")->implode(', ');
            $issue = "Parsed {$fetched} posts but accepted none ({$reasons}); {$streak} run(s) in a row";
        } else {
            Cache::forget("job_feed:{$source}:consecutive_zero_accepts");
            if ($accepted >= self::APPLY_CHECK_MIN_ACCEPTED && $withApply === 0) {
                $issue = "Accepted {$accepted} posts but none has an apply link or email (extraction broken?)";
            }
        }

        Cache::put("job_feed:{$source}:yield_issue", $issue, $ttl);
        if ($issue !== null) {
            Cache::put("job_feed:{$source}:last_warning", $issue, $ttl);
            Cache::put("job_feed:{$source}:last_warning_at", now()->toISOString(), $ttl);
            Log::warning("Job feed {$source} warning: {$issue}");
        }
    }

    /**
     * A previously stored post that now fails the rules (edited into a
     * non-job, or a remote job closed to Saudi Arabia) is unpublished.
     */
    private function retireRejected(string $source, string $externalId): void
    {
        JobNews::query()
            ->where('external_source', $source)
            ->where('external_id', $externalId)
            ->where('is_published', true)
            ->update(['is_published' => false]);
    }

    public function recordFeedSuccess(string $source, int $fetched): void
    {
        Cache::put("job_feed:{$source}:last_success_at", now()->toISOString(), now()->addDays(7));
        Cache::put("job_feed:{$source}:last_fetched_count", $fetched, now()->addDays(7));
        Cache::forget("job_feed:{$source}:consecutive_failures");
        Cache::forget("job_feed:{$source}:consecutive_zero_fetches");
        Cache::forget("job_feed:{$source}:last_error");
        Cache::forget("job_feed:{$source}:last_failure_at");
        Cache::forget("job_feed:{$source}:last_warning");
        Cache::forget("job_feed:{$source}:last_warning_at");
    }

    private function redactSecret(string $message, string $secret): string
    {
        if ($secret === '') {
            return $message;
        }

        $message = str_replace($secret, '[REDACTED]', $message);

        foreach (array_unique([rawurlencode($secret), urlencode($secret)]) as $encoded) {
            if ($encoded !== '' && $encoded !== $secret) {
                $message = str_ireplace($encoded, '[REDACTED]', $message);
            }
        }

        return $message;
    }

    public function recordFeedWarning(string $source, string $reason): void
    {
        $zeroCount = (int) Cache::get("job_feed:{$source}:consecutive_zero_fetches", 0) + 1;
        Cache::put("job_feed:{$source}:consecutive_zero_fetches", $zeroCount, now()->addDays(7));
        Cache::put("job_feed:{$source}:last_warning", $reason, now()->addDays(7));
        Cache::put("job_feed:{$source}:last_warning_at", now()->toISOString(), now()->addDays(7));

        Log::warning("Job feed {$source} warning: {$reason} (count: {$zeroCount})");
    }

    public function recordFeedFailure(string $source, string $error): void
    {
        $failCount = (int) Cache::get("job_feed:{$source}:consecutive_failures", 0) + 1;
        Cache::put("job_feed:{$source}:consecutive_failures", $failCount, now()->addDays(7));
        Cache::put("job_feed:{$source}:last_error", $error, now()->addDays(7));
        Cache::put("job_feed:{$source}:last_failure_at", now()->toISOString(), now()->addDays(7));

        Log::error("Job feed {$source} failed: {$error} (consecutive: {$failCount})");
    }

    /**
     * Get real-time health diagnostic for all configured feeds.
     *
     * @return list<array{
     *     source: string,
     *     name: string,
     *     type: string,
     *     healthy: bool,
     *     last_success_at: ?string,
     *     last_fetched_count: int,
     *     consecutive_failures: int,
     *     consecutive_zero_fetches: int,
     *     consecutive_zero_accepts: int,
     *     last_accepted_count: int,
     *     last_with_apply_count: int,
     *     last_rejections: array<string, int>,
     *     stale: bool,
     *     last_issue: ?string
     * }>
     */
    public function getFeedsHealth(): array
    {
        $health = [];
        foreach ($this->activeFeeds() as $feed) {
            $source = $feed['source'];
            $lastSuccess = Cache::get("job_feed:{$source}:last_success_at");
            $lastCount = (int) Cache::get("job_feed:{$source}:last_fetched_count", 0);
            $consecutiveFails = (int) Cache::get("job_feed:{$source}:consecutive_failures", 0);
            $consecutiveZeroes = (int) Cache::get("job_feed:{$source}:consecutive_zero_fetches", 0);
            $lastError = Cache::get("job_feed:{$source}:last_error");
            $lastWarning = Cache::get("job_feed:{$source}:last_warning");

            // The scheduler runs every few hours; no success for 12 hours
            // means runs are missing or failing silently.
            $stale = $lastSuccess !== null && Carbon::parse($lastSuccess)->lt(now()->subHours(self::STALE_AFTER_HOURS));
            $zeroAccepts = (int) Cache::get("job_feed:{$source}:consecutive_zero_accepts", 0);
            $yieldIssue = Cache::get("job_feed:{$source}:yield_issue");
            $noApply = is_string($yieldIssue) && str_contains($yieldIssue, 'apply link');
            $isHealthy = $consecutiveFails < 3 && $consecutiveZeroes < 3 && ! $stale
                && $zeroAccepts < self::ZERO_ACCEPT_RUNS && ! $noApply;

            $health[] = [
                'source' => $source,
                'name' => $feed['name'],
                'type' => $feed['type'],
                'healthy' => $isHealthy,
                'last_success_at' => $lastSuccess,
                'last_fetched_count' => $lastCount,
                'consecutive_failures' => $consecutiveFails,
                'consecutive_zero_fetches' => $consecutiveZeroes,
                'consecutive_zero_accepts' => $zeroAccepts,
                'last_accepted_count' => (int) Cache::get("job_feed:{$source}:last_accepted_count", 0),
                'last_with_apply_count' => (int) Cache::get("job_feed:{$source}:last_with_apply_count", 0),
                'last_rejections' => (array) Cache::get("job_feed:{$source}:last_rejections", []),
                'stale' => $stale,
                'last_issue' => $stale ? 'No successful run for over '.self::STALE_AFTER_HOURS.' hours' : ($lastError ?: $lastWarning),
            ];
        }

        return $health;
    }

    private function extractCompany(string $text, bool $strict = false): ?string
    {
        if (preg_match('/(?:لدى|في|عن|بـ|بواسطة)?\s*[\(\[]?(?:شركة|مجموعة|مؤسسة|بنك|مصرف|هيئة|مستشفى)\s+([^\)\],،\.\-\n]+)[\)\]]?/u', $text, $matches)) {
            $extracted = trim(strip_tags($matches[1]));
            $extracted = preg_replace('/^(?:عالمية|سعودية|كبرى|رائدة)\s+/u', '', $extracted);
            if (mb_strlen($extracted) >= 2 && mb_strlen($extracted) <= 50) {
                return $extracted;
            }
        }

        if ($strict) {
            return null;
        }

        if (preg_match('/(?:لدى|في|بشركة|بـ|شركة)\s+([\p{Arabic}\w\s]+)/u', $text, $matches)) {
            $extracted = trim($matches[1]);
            if (mb_strlen($extracted) > 2 && mb_strlen($extracted) <= 50) {
                return $extracted;
            }
        }

        if (str_contains($text, '-')) {
            $parts = explode('-', $text);
            $candidate = trim(end($parts));
            if (mb_strlen($candidate) >= 3 && mb_strlen($candidate) <= 40) {
                return $candidate;
            }
        }

        return null;
    }

    private function extractLocation(string $text): ?string
    {
        return $this->matcher->locationLabel($text);
    }
}
