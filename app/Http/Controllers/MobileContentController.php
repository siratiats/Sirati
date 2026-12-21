<?php

namespace App\Http\Controllers;

use App\Cv\CvExportGuard;
use App\Http\Resources\CityResource;
use App\Http\Resources\JobTitleResource;
use App\Models\City;
use App\Models\CvTemplate;
use App\Models\EducationContent;
use App\Models\GeneratedCv;
use App\Models\JobMatch;
use App\Models\JobNews;
use App\Models\JobTitle;
use App\Models\MobileNotification;
use App\Models\User;
use App\Services\Cities\CityResolver;
use App\Services\I18n\ServerText;
use App\Services\Jobs\ApplyLinkExtractor;
use App\Services\Jobs\JobProfileMatcherService;
use App\Services\Jobs\SaudiCities;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

class MobileContentController extends Controller
{
    private ?bool $citiesTableExists = null;

    public function dashboard(Request $request): array
    {
        $language = $this->language($request);
        $user = $request->user();
        $latestGeneratedCv = $user->generatedCvs()->latest()->first();

        return [
            'data' => [
                'profile' => [
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $this->text('serverDashboardStatusActive'),
                ],
                'stats' => [
                    'generated_cvs' => $user->generatedCvs()->count(),
                    'analyses' => $user->cvAnalyses()->count(),
                    'unread_notifications' => $user->mobileNotifications()->whereNull('read_at')->count(),
                ],
                'primary_action' => [
                    'title' => $this->text('serverDashboardCreateCvTitle'),
                    'subtitle' => $this->text('serverDashboardCreateCvSubtitle'),
                    'button_label' => $this->text('serverDashboardCreateCvButton'),
                ],
                'analysis_action' => [
                    'title' => $this->text('serverDashboardAnalyzeTitle'),
                    'subtitle' => $this->text('serverDashboardAnalyzeSubtitle'),
                    'button_label' => $this->text('serverDashboardAnalyzeButton'),
                ],
                'latest_news' => $this->latestNews($language),
                'latest_cv' => $latestGeneratedCv ? [
                    'id' => $latestGeneratedCv->id,
                    'title' => $this->displayTitles($request, [$latestGeneratedCv])[$latestGeneratedCv->id] ?? $latestGeneratedCv->target_job_title,
                    'score_total' => $latestGeneratedCv->score_total,
                    'updated_at' => $latestGeneratedCv->updated_at?->toISOString(),
                ] : null,
            ],
        ];
    }

    /**
     * The newest job the feed would show in this language, as stored. Null when
     * there is none: the home screen never gets invented news.
     *
     * @return array{id: int, title: string, location: ?string, published_at: string}|null
     */
    private function latestNews(string $language): ?array
    {
        // Wrapped in an array because Cache::remember() treats bare null as a miss.
        $cached = Cache::remember(
            JobNews::latestNewsCacheKey($language),
            now()->addMinutes(5),
            static function () use ($language): array {
                $item = JobNews::query()
                    ->where(fn ($q) => $q->where('language', $language)->orWhereNotNull('external_source'))
                    ->active()
                    ->whereNotNull('published_at')
                    ->latest('published_at')
                    ->latest('id')
                    ->first();

                return [
                    'item' => $item === null ? null : [
                        'id' => $item->id,
                        'title' => $item->title,
                        'location' => $item->location,
                        'published_at' => $item->published_at->toISOString(),
                    ],
                ];
            }
        );

        return $cached['item'] ?? null;
    }

    /**
     * A copy created by applying Job Match edits keeps its original's headline, so the CV
     * lists show it as "<headline> — <job title>" (or "(tailored)") to tell the two apart.
     *
     * @param  iterable<GeneratedCv>  $cvs
     * @return array<int, string> display title by generated CV id
     */
    private function displayTitles(Request $request, iterable $cvs): array
    {
        $cvs = collect($cvs);
        $matches = JobMatch::where('user_id', $request->user()->id)
            ->whereIn('applied_generated_cv_id', $cvs->pluck('id'))
            ->get(['applied_generated_cv_id', 'target_job_title'])
            ->keyBy('applied_generated_cv_id');

        return $cvs->mapWithKeys(function (GeneratedCv $cv) use ($matches): array {
            $base = (string) ($cv->target_job_title ?: $cv->full_name);
            $match = $matches->get($cv->id);
            if ($match === null) {
                return [$cv->id => $base];
            }
            $job = trim((string) $match->target_job_title);
            $title = $job !== '' && mb_strtolower($job) !== mb_strtolower(trim($base))
                ? $base.' — '.$job
                : $this->text('serverMyCvsTailoredTitle', ['title' => $base]);

            return [$cv->id => $title];
        })->all();
    }

    public function myCvs(Request $request): array
    {
        $publicBaseUrl = rtrim((string) config('app.public_url', 'https://siratie.com'), '/');
        $perPage = min(50, max(1, (int) $request->integer('per_page', 20)));
        $page = max(1, (int) $request->integer('page', 1));
        $baseQuery = $request->user()->generatedCvs();
        $total = (clone $baseQuery)->count();
        $cvs = $baseQuery
            ->latest('updated_at')
            ->latest('id')
            ->forPage($page, $perPage)
            ->get();
        $titles = $this->displayTitles($request, $cvs);
        // The same answer the PDF endpoint gives, so a free account sees the
        // download as Premium before it taps it.
        $canDownload = app(SubscriptionGate::class)->allowsDownload($request->user());
        $items = $cvs->map(function (GeneratedCv $cv) use ($publicBaseUrl, $titles, $canDownload): array {
            $signedPath = URL::temporarySignedRoute(
                'api.generated-cvs.pdf',
                now()->addDays(7),
                ['generatedCv' => $cv->id],
                false
            );

            $export = CvExportGuard::exportState($cv);

            return [
                'id' => $cv->id,
                'title' => $titles[$cv->id] ?? ($cv->target_job_title ?: $cv->full_name),
                // The CV's own language, not the app's: templates and text direction follow it (#21).
                'language' => $cv->language,
                'updated_label' => $this->updatedLabel($cv->updated_at),
                // The app picks Home's latest CV by this time.
                'updated_at' => $cv->updated_at?->toIso8601String(),
                'badge' => $cv->score_total === null ? '' : 'ATS '.$cv->score_total.'%',
                'score_total' => $cv->score_total,
                'is_draft' => $export['blocked_reason'] === CvExportGuard::BLOCKED_GENERATING,
                'can_download' => $canDownload,
                'export' => $export,
                'pdf_url' => $publicBaseUrl.$signedPath,
                'template_pdf_url' => $publicBaseUrl.$signedPath,
            ];
        })->values();

        return [
            'data' => [
                'title' => $this->text('serverMyCvsTitle'),
                'summary' => $this->text('serverMyCvsSummary', ['count' => $total]),
                'total' => $total,
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'has_more' => ($page * $perPage) < $total,
                'items' => $items,
            ],
        ];
    }

    public function jobTitles(Request $request): JsonResponse|Response
    {
        $titles = Cache::remember(JobTitle::ACTIVE_CACHE_KEY, now()->addDay(), function () {
            return JobTitle::query()
                ->active()
                ->orderBy('sort_order')
                ->orderBy('name_ar')
                ->get();
        });

        return $this->withEtag($request, JobTitleResource::collection($titles)->toResponse($request), 86400);
    }

    public function cities(Request $request): JsonResponse|Response
    {
        $cities = Cache::remember('mobile.cities.active.v1', now()->addDay(), function () {
            return City::query()
                ->active()
                ->ordered()
                ->get();
        });

        return $this->withEtag($request, CityResource::collection($cities)->toResponse($request), 86400);
    }

    public function cvTemplates(Request $request): JsonResponse|Response
    {
        $language = $this->language($request);

        $templates = Cache::remember(CvTemplate::ACTIVE_CACHE_KEY, now()->addDay(), static function (): array {
            return CvTemplate::query()
                ->active()
                ->ordered()
                ->get()
                ->map(static fn (CvTemplate $template): array => [
                    'id' => $template->id,
                    'slug' => $template->slug,
                    'name_ar' => $template->name_ar,
                    'name_en' => $template->name_en,
                    'preview_image_path' => $template->preview_image_path,
                    'language_direction' => $template->language_direction,
                    'supported_languages' => $template->supported_languages ?: ['ar', 'en'],
                    'supported_sections' => $template->supported_sections ?: [],
                    'is_default' => $template->is_default,
                    'is_premium' => $template->isPremium(),
                ])
                ->values()
                ->all();
        });

        $items = collect($templates)
            ->filter(static fn (array $template): bool => in_array($language, $template['supported_languages'], true))
            ->map(static fn (array $template): array => [
                'id' => $template['id'],
                'slug' => $template['slug'],
                'name' => $language === 'en' ? $template['name_en'] : $template['name_ar'],
                'name_ar' => $template['name_ar'],
                'name_en' => $template['name_en'],
                'preview_image_url' => $template['preview_image_path'] ? asset('storage/'.$template['preview_image_path']) : null,
                'language_direction' => $template['language_direction'],
                'supported_languages' => $template['supported_languages'],
                'supported_sections' => $template['supported_sections'],
                'is_default' => $template['is_default'],
                'is_premium' => $template['is_premium'],
            ])
            ->values();

        $response = response()->json([
            'data' => [
                'title' => $this->text('serverCvTemplatesTitle'),
                'subtitle' => $this->text('serverCvTemplatesSubtitle'),
                'items' => $items,
            ],
        ]);

        return $this->withEtag($request, $response, 300, varyAcceptLanguage: true);
    }

    public function education(Request $request): array
    {
        $language = $this->language($request);
        $selectedType = in_array($request->query('type'), ['news', 'certificate', 'study'], true)
            ? $request->query('type')
            : 'study';
        $contents = collect(Cache::remember(
            EducationContent::cacheKey($language),
            now()->addMinutes(10),
            static function () use ($language): array {
                return EducationContent::query()
                    ->where('language', $language)
                    ->where('is_published', true)
                    ->orderBy('sort_order')
                    ->latest()
                    ->get()
                    ->map(static fn (EducationContent $content): array => [
                        'id' => $content->id,
                        'type' => $content->type,
                        'is_featured' => (bool) $content->is_featured,
                        'icon' => $content->icon,
                        'title' => $content->title,
                        'body' => $content->body,
                        'duration_label' => $content->duration_label,
                        'badge' => $content->badge,
                        'button_label' => $content->button_label,
                    ])
                    ->all();
            }
        ));

        $studyCards = $contents
            ->where('type', $selectedType)
            ->where('is_featured', false)
            ->take(6)
            ->values()
            ->map(static fn (array $content): array => [
                'id' => $content['id'],
                'icon' => $content['icon'] ?: 'book',
                'title' => $content['title'],
                'body' => $content['body'],
                'duration' => $content['duration_label'] ?: null,
            ]);

        $featuredContent = $contents
            ->where('type', $selectedType)
            ->where('is_featured', true)
            ->first();

        $featuredCourse = $featuredContent ? [
            'id' => $featuredContent['id'],
            // Only a badge an editor wrote: "Recommended for you" would claim a personal pick.
            'badge' => $featuredContent['badge'] ?: null,
            'title' => $featuredContent['title'],
            'body' => $featuredContent['body'],
            'button_label' => $featuredContent['button_label'] ?: $this->text('serverEducationStartLearning'),
        ] : null;

        // The signed-in user's own role, never a content row's or a default one.
        $targetRole = app(JobProfileMatcherService::class)
            ->roleNameFor($request->user('sanctum') ?? $request->user(), $language);

        return [
            'data' => [
                'title' => $this->text('serverEducationTitle'),
                'subtitle' => $this->text('serverEducationSubtitle'),
                'target_label' => $this->text('serverEducationTargetLabel'),
                'target_role' => $targetRole,
                'tabs' => [
                    ['key' => 'news', 'label' => $this->text('serverEducationTabNews')],
                    ['key' => 'certificate', 'label' => $this->text('serverEducationTabCertificates')],
                    ['key' => 'study', 'label' => $this->text('serverEducationTabStudy')],
                ],
                'selected_type' => $selectedType,
                // Stored content only: an empty catalog is an empty list, not sample courses.
                'study_cards' => $studyCards->all(),
                'featured_course' => $featuredCourse,
            ],
        ];
    }

    public function educationShow(Request $request, EducationContent $educationContent): array
    {
        abort_unless($educationContent->is_published, 404);

        return [
            'data' => [
                'id' => $educationContent->id,
                'language' => $educationContent->language,
                'type' => $educationContent->type,
                'title' => $educationContent->title,
                'body' => $educationContent->body,
                'duration' => $educationContent->duration_label,
                'target_role' => $educationContent->target_role,
                'badge' => $educationContent->badge,
                'button_label' => $educationContent->button_label
                    ?: $this->text('serverEducationStartLearning'),
                'icon' => $educationContent->icon,
                'is_featured' => $educationContent->is_featured,
                'created_at' => $educationContent->created_at?->toISOString(),
                'updated_at' => $educationContent->updated_at?->toISOString(),
            ],
        ];
    }

    public function jobNews(Request $request): array
    {
        $language = $this->language($request);
        $user = $request->user('sanctum') ?? $request->user();
        $scalar = static function (mixed $value, string $default = ''): string {
            return is_string($value) ? trim($value) : $default;
        };
        $categoryRaw = $request->query('category');
        $category = $this->jobNewsCategory(is_string($categoryRaw) ? $categoryRaw : null);
        $preset = $scalar($request->query('preset'), 'all');
        $rawSearch = $request->query('q') ?? $request->query('query');
        $search = mb_substr($scalar($rawSearch), 0, 120);
        $rawJobTitleId = $request->query('job_title_id');
        $jobTitleId = (is_string($rawJobTitleId) || is_int($rawJobTitleId)) && trim((string) $rawJobTitleId) !== ''
            ? (int) $rawJobTitleId
            : null;
        $city = ($c = $scalar($request->query('city'))) !== '' ? $c : null;
        $region = ($r = $scalar($request->query('region'))) !== '' ? $r : null;
        $isRemote = $request->boolean('is_remote', false);
        $isVerified = $request->has('is_verified') ? $request->boolean('is_verified') : null;
        $sourceType = ($s = $scalar($request->query('source_type'))) !== '' ? $s : null;
        $employmentType = ($e = $scalar($request->query('employment_type'))) !== '' ? $e : null;
        $experienceLevel = ($x = $scalar($request->query('experience_level'))) !== '' ? $x : null;

        // One instance so its per-request cache (CV target title) serves both
        // the filter and the profile context (SIRATI-97).
        $matcher = app(JobProfileMatcherService::class);

        // Curated listings are written per app language; aggregated posts carry
        // the language they were written in and are shown in both.
        $query = JobNews::query()
            ->with('jobTitle')
            ->where(fn ($q) => $q->where('language', $language)->orWhereNotNull('external_source'))
            ->active()
            ->orderBy('sort_order')
            // Newest day first; within a day, posts the user can act on
            // (a link or an email) come before ones without.
            ->orderByRaw('DATE(published_at) DESC')
            ->orderByRaw('CASE WHEN apply_url IS NULL AND apply_email IS NULL THEN 1 ELSE 0 END')
            ->latest('published_at')
            ->latest('id');

        $applyRemoteFilter = static function ($q): void {
            $q->where('is_remote', true)
                ->orWhereJsonContains('city_slugs', 'remote')
                ->orWhere('city', 'remote');
        };

        // Preset handling
        if ($preset === 'gov') {
            $query->where('source_type', 'gov');
        } elseif ($preset === 'enterprise') {
            $query->where('source_type', 'enterprise');
        } elseif ($preset === 'tamheer') {
            $query->where(function ($q): void {
                $q->where('source_type', 'tamheer')
                    ->orWhere('employment_type', 'tamheer');
            });
        } elseif ($preset === 'remote') {
            $query->where($applyRemoteFilter);
        } elseif ($preset === 'matched') {
            $matcher->applyMatchedFilter($query, $user);
        }

        // Direct filters. Verified means the row was verified: a government or
        // company source type alone verifies nothing.
        if ($isVerified === true) {
            $query->verified();
        }

        if ($sourceType !== null && $sourceType !== 'all') {
            $query->where('source_type', $sourceType);
        }

        if ($employmentType !== null && $employmentType !== 'all') {
            $query->where('employment_type', $employmentType);
        }

        if ($experienceLevel !== null && $experienceLevel !== 'all') {
            $query->where('experience_level', $experienceLevel);
        }

        if ($jobTitleId !== null) {
            $query->where('job_title_id', $jobTitleId);
        }

        if ($city !== null && strtolower($city) !== 'all') {
            $slug = app(CityResolver::class)->resolveSingle($city, false) ?? strtolower($city);
            $query->where(function ($q) use ($slug, $city): void {
                $q->whereJsonContains('city_slugs', $slug)
                    ->orWhere('city', $slug);

                if ($city !== $slug) {
                    $q->orWhere('city', $city);
                }

                if ($slug === 'remote') {
                    $q->orWhere('is_remote', true);
                }
            });
        }

        if (SaudiCities::isRegion($region)) {
            $regionCodes = SaudiCities::codesInRegion($region);
            if ($this->hasCitiesTable()) {
                $dbCities = City::query()
                    ->active()
                    ->where('region', $region)
                    ->get(['code', 'slug']);

                foreach ($dbCities as $dbCity) {
                    if (filled($dbCity->slug)) {
                        $regionCodes[] = (string) $dbCity->slug;
                    }
                    if (filled($dbCity->code)) {
                        $regionCodes[] = (string) $dbCity->code;
                    }
                }
            }
            $regionCodes = array_values(array_unique($regionCodes));

            $query->where(function ($q) use ($regionCodes): void {
                $q->whereIn('city', $regionCodes);
                foreach ($regionCodes as $code) {
                    $q->orWhereJsonContains('city_slugs', $code);
                }
            });
        }

        if ($request->has('is_remote') && $isRemote) {
            $query->where($applyRemoteFilter);
        }

        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $pattern = "%{$escaped}%";
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("company LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("location LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("body LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        if ($user !== null) {
            $user->loadMissing('jobTitle');
        }

        $links = app(ApplyLinkExtractor::class);
        $serverText = app(ServerText::class);

        $items = $query
            ->limit($category === null ? 30 : 80)
            ->get()
            ->map(fn (JobNews $item): array => [
                'item' => $item,
                'category' => $this->inferJobCategory($item),
            ])
            ->filter(fn (array $entry): bool => $category === null || $entry['category'] === $category)
            ->take(30)
            ->map(fn (array $entry): array => $this->jobNewsPayload(
                $entry['item'],
                $matcher,
                $links,
                $serverText,
                $entry['category'],
            ))
            ->values();

        return [
            'data' => [
                // The feed mixes verified and unverified rows, so it never claims either (#15).
                'title' => $this->text('serverJobsTitle'),
                'subtitle' => $this->text('serverJobsSubtitle'),
                'selected_category' => $category ?? 'all',
                'selected_preset' => $preset,
                'selected_region' => SaudiCities::isRegion($region) ? $region : 'all',
                'profile_context' => [
                    'has_profile' => $matcher->hasRole($user),
                    'job_title_id' => $user?->job_title_id,
                    'job_title_name' => $matcher->roleNameFor($user, $language),
                    'location' => $user?->location,
                    'city_code' => $user?->city_code,
                ],
                'items' => $items,
            ],
        ];
    }

    public function jobNewsShow(Request $request, JobNews $jobNews): array
    {
        $today = today();

        abort_unless(
            $jobNews->is_published
                && ($jobNews->valid_from === null || $jobNews->valid_from->lessThanOrEqualTo($today))
                && ($jobNews->valid_until === null || $jobNews->valid_until->greaterThanOrEqualTo($today)),
            404
        );

        return ['data' => $this->jobNewsPayload($jobNews)];
    }

    public function notifications(Request $request): array
    {
        $items = $request->user()->mobileNotifications()
            ->latest()
            ->limit(50)
            ->get()
            ->map(fn (MobileNotification $notification): array => $this->notificationPayload($notification));

        return [
            'data' => [
                'unread_count' => $request->user()->mobileNotifications()->whereNull('read_at')->count(),
                'items' => $items,
            ],
        ];
    }

    public function markNotificationRead(Request $request, MobileNotification $notification): array
    {
        abort_unless($notification->user_id === $request->user()->id, 404);

        if ($notification->read_at === null) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return ['data' => $this->notificationPayload($notification->refresh())];
    }

    public function markAllNotificationsRead(Request $request): array
    {
        $request->user()->mobileNotifications()
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ['message' => $this->text('serverNotificationsAllRead')];
    }

    private function jobNewsPayload(
        JobNews $item,
        ?JobProfileMatcherService $formatter = null,
        ?ApplyLinkExtractor $links = null,
        ?ServerText $serverText = null,
        ?string $category = null,
    ): array {
        $formatter ??= app(JobProfileMatcherService::class);
        $links ??= app(ApplyLinkExtractor::class);
        $serverText ??= app(ServerText::class);

        // Aggregated posts retire on an internal date, not a stated deadline,
        // so only curated listings show "apply by".
        $validUntilLabel = null;
        if ($item->valid_until !== null && $item->external_source === null) {
            $validUntilLabel = $serverText->get('serverJobsApplyBy', ['date' => $serverText->date($item->valid_until)]);
        }

        $sourceInfo = $formatter->formatSourceType($item->source_type ?? 'general');
        $salaryRange = $formatter->formatSalary($item->salary_min, $item->salary_max);

        // Re-checked on every response, so rows stored under older rules can
        // never offer Telegram or a social page as "Apply", and descriptions
        // never leak raw URLs or third-party aggregator publisher names.
        $apply = $links->resolve($item->apply_url, $item->apply_email);
        $sanitized = $this->sanitizedJobNewsBody($item, $links);
        $cleanBody = $sanitized['body'];
        $applyInstructions = $apply['method'] === ApplyLinkExtractor::METHOD_NONE
            ? $sanitized['apply_instructions']
            : null;

        return [
            'id' => $item->id,
            'language' => $item->language,
            'title' => $item->title,
            'company' => $item->company,
            'location' => $item->location,
            'city' => $item->city,
            'is_remote' => (bool) $item->is_remote,
            'body' => $cleanBody,
            'category' => $category ?? $this->inferJobCategory($item),
            'job_title_id' => $item->job_title_id,
            'url' => null,
            'source_url' => null,
            'source_name' => null,
            'apply_method' => $apply['method'],
            'apply_url' => $apply['url'],
            'apply_email' => $apply['email'],
            'apply_instructions' => $applyInstructions,
            'share_url' => $item->publicUrl(),
            'valid_from' => $item->valid_from?->toDateString(),
            'valid_until' => $item->valid_until?->toDateString(),
            'valid_until_label' => $validUntilLabel,
            'published_label' => $item->published_at?->diffForHumans(),
            'published_at' => $item->published_at?->toISOString(),
            'is_verified' => (bool) $item->is_verified,
            'source_type' => $item->source_type ?? 'general',
            'source_type_label' => $sourceInfo['label'],
            'source_badge' => $sourceInfo['badge'],
            'employment_type' => $item->employment_type ?? 'full_time',
            'experience_level' => $item->experience_level,
            'salary_range' => $salaryRange,
            'skills_required' => $item->skills_required ?? [],
        ];
    }

    private function jobNewsCategory($value): ?string
    {
        $category = trim((string) $value);

        return in_array($category, ['tech', 'finance', 'health'], true) ? $category : null;
    }

    private function inferJobCategory(JobNews $item): string
    {
        $text = mb_strtolower(implode(' ', array_filter([
            $item->title,
            $item->company,
            $item->location,
            $item->body,
        ])), 'UTF-8');

        $keywordMap = [
            'tech' => [
                'developer', 'engineer', 'software', 'frontend', 'backend', 'full stack', 'flutter', 'laravel', 'data', 'database', 'cyber', 'cloud', 'devops', 'programmer', 'it', 'qa', 'ui', 'ux',
                'مهندس برمجيات', 'برمجيات', 'برمجة', 'مبرمج', 'مطور', 'تقنية', 'تقنيه', 'حاسب', 'بيانات', 'سيبراني', 'الأمن السيبراني',
            ],
            'finance' => [
                'finance', 'financial', 'accountant', 'accounting', 'bank', 'banking', 'investment', 'treasury', 'payroll', 'audit', 'auditor', 'tax', 'credit',
                'محاسب', 'محاسبة', 'مالية', 'ماليه', 'مالي', 'بنك', 'مصرف', 'مصرفي', 'تدقيق', 'مدقق', 'ضريبة', 'ضريبه', 'استثمار', 'ائتمان', 'رواتب',
            ],
            'health' => [
                'health', 'healthcare', 'medical', 'doctor', 'nurse', 'nursing', 'clinic', 'hospital', 'pharma', 'pharmacy', 'patient', 'laboratory',
                'طبيب', 'ممرض', 'ممرضة', 'تمريض', 'صحة', 'صحي', 'مستشفى', 'عيادة', 'صيدلي', 'صيدلة', 'مختبر', 'طبي', 'رعاية صحية',
            ],
        ];

        // Whole-word matching: substring hits such as "it " inside "Audit " or "Unit "
        // must not classify a posting. Latin keywords of 4+ letters tolerate common
        // inflections; Arabic keywords tolerate the attached ال/و/ب/ل/ف prefixes.
        foreach ($keywordMap as $category => $keywords) {
            foreach ($keywords as $keyword) {
                $quoted = preg_quote($keyword, '/');
                if (preg_match('/\p{Arabic}/u', $keyword) === 1) {
                    $body = '(?:ال|[وبلفك])?'.$quoted;
                } elseif (mb_strlen($keyword, 'UTF-8') >= 4) {
                    $body = $quoted.'(?:s|es|ing|er|ers)?';
                } else {
                    $body = $quoted;
                }

                if (preg_match('/(?<![\p{L}\p{N}])'.$body.'(?![\p{L}\p{N}])/u', $text) === 1) {
                    return $category;
                }
            }
        }

        return 'general';
    }

    private function notificationPayload(MobileNotification $notification): array
    {
        $params = is_array($notification->text_params) ? $notification->text_params : [];
        $matchPercent = isset($params['matchPercent']) && is_numeric($params['matchPercent'])
            ? (int) $params['matchPercent']
            : null;
        $jobId = is_string($notification->action_url)
            && preg_match('#^job-news/(\d+)(?:\?|$)#', $notification->action_url, $m) === 1
            ? (int) $m[1]
            : null;

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->displayTitle(),
            'body' => $notification->displayBody(),
            'action_type' => $notification->action_type,
            'action_url' => $notification->action_url,
            'job_id' => $jobId,
            'match_percent' => $matchPercent,
            'is_read' => $notification->read_at !== null,
            'created_label' => $notification->created_at?->diffForHumans(),
            'created_at' => $notification->created_at?->toISOString(),
            'read_at' => $notification->read_at?->toISOString(),
        ];
    }

    /**
     * The content language (ar or en) rows are read in: ?lang= when it names one,
     * else the bundled language the caller's app language falls back to.
     */
    private function language(Request $request): string
    {
        $lang = $request->query('lang');

        return in_array($lang, ['ar', 'en'], true) ? $lang : app(ServerText::class)->contentLanguage();
    }

    /** A catalog label in the caller's app language (#12). */
    private function text(string $key, array $params = []): string
    {
        return app(ServerText::class)->get($key, $params);
    }

    private function updatedLabel(?Carbon $date): string
    {
        if (! $date) {
            return $this->text('serverMyCvsUpdatedUnknown');
        }

        return $this->text('serverMyCvsUpdated', ['date' => app(ServerText::class)->date($date)]);
    }

    /**
     * @return array{body: string, apply_instructions: ?string}
     */
    private function sanitizedJobNewsBody(JobNews $item, ApplyLinkExtractor $links): array
    {
        $compute = static function () use ($item, $links): array {
            $rawBody = (string) $item->body;

            return [
                'body' => $links->sanitizeBodyForDisplay($rawBody),
                'apply_instructions' => $links->applyInstructions($rawBody),
            ];
        };

        if ($item->id === null || $item->updated_at === null) {
            return $compute();
        }

        return Cache::remember(
            JobNews::sanitizedBodyCacheKey((int) $item->id, $item->updated_at->getTimestamp()),
            now()->addDay(),
            $compute
        );
    }

    private function hasCitiesTable(): bool
    {
        static $productionHasCities = false;

        if ($productionHasCities && app()->environment('production')) {
            return true;
        }

        if ($this->citiesTableExists !== null) {
            return $this->citiesTableExists;
        }

        $exists = Schema::hasTable('cities');
        $this->citiesTableExists = $exists;

        // Only persist across requests in production once present so tests/migrations stay clean.
        if ($exists && app()->environment('production')) {
            $productionHasCities = true;
        }

        return $exists;
    }

    private function withEtag(
        Request $request,
        JsonResponse $response,
        int $maxAge,
        bool $varyAcceptLanguage = false,
    ): JsonResponse|Response {
        $etag = '"'.sha1((string) $response->getContent()).'"';
        $headers = [
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age='.$maxAge,
        ];
        if ($varyAcceptLanguage) {
            $headers['Vary'] = 'Accept-Language';
        }

        if ($this->matchesEtag((string) $request->header('If-None-Match', ''), $etag)) {
            return response('', 304, $headers);
        }

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private function matchesEtag(string $ifNoneMatch, string $etag): bool
    {
        if (trim($ifNoneMatch) === '') {
            return false;
        }

        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === '*' || $candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
