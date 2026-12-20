<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendNotificationRequest;
use App\Jobs\SendBulkNotificationJob;
use App\Models\City;
use App\Models\JobTitle;
use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\AtsScoringService;
use App\Services\Notifications\CityInferenceService;
use App\Services\Notifications\NotificationCampaignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class NotificationController extends Controller
{
    use AuthorizesAdmin;

    /** Dispatch user IDs to bulk-send jobs in batches of this size. */
    private const NOTIFICATION_CHUNK = 500;

    /** A 'sending' campaign with no processed chunks after this long looks stalled. */
    private const CAMPAIGN_STALLED_MINUTES = 3;

    public function __construct(
        private readonly NotificationCampaignService $campaignService,
        private readonly CityInferenceService $cityInference,
    ) {}

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        $stalledCampaigns = NotificationCampaign::whereIn('status', [
            NotificationCampaign::STATUS_QUEUED,
            NotificationCampaign::STATUS_SENDING,
        ])
            ->where('chunks_completed', 0)
            ->where('sent_count', 0)
            ->where('created_at', '<', now()->subMinutes(self::CAMPAIGN_STALLED_MINUTES))
            ->latest()
            ->get(['id', 'title', 'created_at']);

        $cities = collect();
        if (Schema::hasTable('cities')) {
            $query = City::query()->where('is_active', true);
            if (Schema::hasColumn('cities', 'sort_weight')) {
                $query->orderByDesc('sort_weight')->orderBy('name_en');
            } else {
                $query->orderBy('sort_order')->orderBy('name_en');
            }
            $cities = $query->get();
        }

        return view('admin.notifications', [
            'campaigns' => NotificationCampaign::latest()
                ->paginate(15, ['*'], 'campaigns_page')
                ->withQueryString(),
            'stalledCampaigns' => $stalledCampaigns,
            'stalledAfterMinutes' => self::CAMPAIGN_STALLED_MINUTES,
            'cities' => $cities,
            'jobTitles' => JobTitle::query()
                ->active()
                ->orderBy('sort_order')
                ->orderBy('name_ar')
                ->get(['id', 'slug', 'name_ar', 'name_en', 'category']),
            'jobTitleCategories' => array_keys(AtsScoringService::jobKeywords()),
            'notificationStats' => Cache::remember('admin:notifications:stats', 30, static fn (): array => [
                'reachable_users' => User::whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))->count(),
                'active_tokens' => UserFcmToken::where('is_active', true)->count(),
                'sent_total' => MobileNotification::count(),
            ]),
        ]);
    }

    /** Live recipient-count preview for the compose form (#5). */
    public function recipientCount(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(SendNotificationRequest::audienceRules());

        $targetCity = filled($validated['target_city'] ?? null)
            ? ($this->cityInference->resolveRaw((string) $validated['target_city']) ?? strtolower(trim((string) $validated['target_city'])))
            : null;
        $targetLanguage = filled($validated['target_language'] ?? null) ? strtolower(trim((string) $validated['target_language'])) : null;
        $targetSegment = filled($validated['target_segment'] ?? null) ? (string) $validated['target_segment'] : 'all';
        $jobTitleIds = array_map('intval', $validated['job_title_ids'] ?? []);
        $category = $validated['job_title_category'] ?? null;

        if ($validated['audience'] === 'all' && $jobTitleIds === [] && ! filled($category)) {
            $count = $this->campaignService->estimateAudienceCount(
                targetCity: $targetCity,
                targetLanguage: $targetLanguage,
                targetSegment: $targetSegment,
            );

            return response()->json(['count' => $count]);
        }

        $count = $this->recipientQuery(
            audience: $validated['audience'],
            emails: $validated['emails'] ?? null,
            jobTitleIds: $jobTitleIds,
            category: $category,
            targetCity: $targetCity,
            targetLanguage: $targetLanguage,
            targetSegment: $targetSegment,
        )->count();

        return response()->json(['count' => $count]);
    }

    public function send(SendNotificationRequest $request)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validated();

        $isTest = ($validated['mode'] ?? 'send') === 'test';
        $targetCity = filled($validated['target_city'] ?? null)
            ? ($this->cityInference->resolveRaw((string) $validated['target_city']) ?? strtolower(trim((string) $validated['target_city'])))
            : null;
        $targetLanguage = filled($validated['target_language'] ?? null) ? strtolower(trim((string) $validated['target_language'])) : null;
        $targetSegment = filled($validated['target_segment'] ?? null) ? (string) $validated['target_segment'] : 'all';
        $deepLinkType = filled($validated['deep_link_type'] ?? null) ? (string) $validated['deep_link_type'] : null;
        $type = filled($validated['type'] ?? null) ? (string) $validated['type'] : 'info';
        $urgentBypass = (bool) ($validated['urgent_bypass_quiet_hours'] ?? false);

        $titleAr = filled($validated['title_ar'] ?? null) ? (string) $validated['title_ar'] : (string) ($validated['title'] ?? '');
        $titleEn = filled($validated['title_en'] ?? null) ? (string) $validated['title_en'] : null;
        $bodyAr = filled($validated['body_ar'] ?? null) ? (string) $validated['body_ar'] : (string) ($validated['body'] ?? '');
        $bodyEn = filled($validated['body_en'] ?? null) ? (string) $validated['body_en'] : null;

        // Route targeted city/language/segment or deep-link campaigns through the unified
        // per-user NotificationCampaignService (policy + NotificationDecision + inbox mirror).
        $useUnifiedCampaign = ! $isTest
            && $validated['audience'] === 'all'
            && empty($validated['job_title_ids'])
            && ! filled($validated['job_title_category'] ?? null)
            && ($targetCity !== null || $targetLanguage !== null || $targetSegment !== 'all' || $deepLinkType !== null || $urgentBypass);

        if ($useUnifiedCampaign) {
            $estimated = $this->campaignService->estimateAudienceCount(
                targetCity: $targetCity,
                targetLanguage: $targetLanguage,
                targetSegment: $targetSegment,
            );

            if ($estimated === 0) {
                return redirect()->route('admin.notifications.index')
                    ->with('status', 'No reachable users matched — nothing was queued.');
            }

            $campaign = NotificationCampaign::create([
                'title' => $titleAr ?: ($titleEn ?: 'Campaign'),
                'body' => $bodyAr ?: ($bodyEn ?: ''),
                'title_ar' => $titleAr ?: null,
                'title_en' => $titleEn,
                'body_ar' => $bodyAr ?: null,
                'body_en' => $bodyEn,
                'type' => $type,
                'action_type' => $validated['action_type'] ?? null,
                'action_url' => $validated['action_url'] ?? null,
                // notification_campaigns.audience is VARCHAR(40); the full city lives in target_city.
                'audience' => $targetCity ? mb_substr("city:{$targetCity}", 0, 40) : 'all',
                'target_city' => $targetCity,
                'target_language' => $targetLanguage,
                'target_segment' => $targetSegment,
                'deep_link_type' => $deepLinkType ?: 'jobs',
                'deep_link_payload' => $targetCity ? ['city' => $targetCity] : null,
                'urgent_bypass_quiet_hours' => $urgentBypass,
                'sent_by' => $request->user()->email,
                'created_by' => $request->user()->id,
                'status' => NotificationCampaign::STATUS_DRAFT,
            ]);

            $this->campaignService->dispatch($campaign);
            Cache::forget('admin:notifications:stats');

            return redirect()->route('admin.notifications.index')
                ->with('status', "Campaign queued for up to {$estimated} eligible recipient(s).");
        }

        // Legacy email / job-title / test sends.
        $query = $isTest
            ? User::whereKey($request->user()->id)
                ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            : $this->recipientQuery(
                audience: $validated['audience'],
                emails: $validated['emails'] ?? null,
                jobTitleIds: array_map('intval', $validated['job_title_ids'] ?? []),
                category: $validated['job_title_category'] ?? null,
                targetCity: $targetCity,
                targetLanguage: $targetLanguage,
                targetSegment: $targetSegment,
            );

        $userIds = $query->pluck('id')->all();

        if ($userIds === []) {
            $reason = $isTest
                ? 'Your admin account has no active device — open the app and sign in first.'
                : 'No reachable users matched — nothing was queued.';

            return redirect()->route('admin.notifications.index')->with('status', $reason);
        }

        $campaign = NotificationCampaign::create([
            'title' => $titleAr,
            'body' => $bodyAr,
            'title_ar' => $titleAr,
            'title_en' => $titleEn,
            'body_ar' => $bodyAr,
            'body_en' => $bodyEn,
            'type' => $type,
            'action_type' => $validated['action_type'] ?? null,
            'action_url' => $validated['action_url'] ?? null,
            'audience' => $isTest ? 'test' : $validated['audience'],
            'target_city' => $targetCity,
            'target_language' => $targetLanguage,
            'target_segment' => $targetSegment,
            'deep_link_type' => $deepLinkType ?: 'notifications',
            'urgent_bypass_quiet_hours' => $urgentBypass,
            'sent_by' => $request->user()->email,
            'created_by' => $request->user()->id,
            'recipients_queued' => count($userIds),
            'chunks_total' => (int) ceil(count($userIds) / self::NOTIFICATION_CHUNK),
            'status' => 'sending',
        ]);

        foreach (array_chunk($userIds, self::NOTIFICATION_CHUNK) as $chunk) {
            SendBulkNotificationJob::dispatch(
                userIds: $chunk,
                title: $campaign->title,
                body: $campaign->body,
                type: $campaign->type,
                actionType: $campaign->action_type,
                actionUrl: $campaign->action_url,
                campaignId: $campaign->id,
            );
        }

        Cache::forget('admin:notifications:stats');

        $message = $isTest
            ? 'Test notification queued to your device.'
            : "Notification queued for {$campaign->recipients_queued} recipient(s).";

        return redirect()->route('admin.notifications.index')->with('status', $message);
    }

    /**
     * Build the recipient query shared by the send action and the count preview.
     * Only users with at least one active device token are ever included.
     *
     * @param  list<int>  $jobTitleIds
     */
    private function recipientQuery(
        string $audience,
        ?string $emails,
        array $jobTitleIds = [],
        ?string $category = null,
        ?string $targetCity = null,
        ?string $targetLanguage = null,
        string $targetSegment = 'all',
    ) {
        $query = User::whereNotNull('email_verified_at')
            ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            ->whereDoesntHave('notificationPreference', fn ($q) => $q->where('enabled', false));

        if ($audience === 'emails') {
            $list = collect(preg_split('/[\s,;]+/', (string) $emails))
                ->map(fn ($email) => trim($email))
                ->filter()
                ->unique()
                ->values();

            // No emails supplied → match nobody rather than everybody.
            $query->whereIn('email', $list->isEmpty() ? [''] : $list->all());
        }

        $jobTitleIds = array_values(array_filter($jobTitleIds));
        if ($jobTitleIds !== []) {
            $query->whereIn('job_title_id', $jobTitleIds);
        }

        if (filled($category)) {
            $query->whereHas('jobTitle', fn ($q) => $q->where('category', $category));
        }

        if (filled($targetCity)) {
            $resolvedCity = $this->cityInference->resolveRaw($targetCity) ?? strtolower(trim($targetCity));
            $slugs = $this->cityInference->equivalentSlugs($resolvedCity);
            $query->where(function ($q) use ($slugs): void {
                $q->whereHas('notificationPreference', fn ($p) => $p->whereIn('preferred_city', $slugs))
                    ->orWhere(function ($fallback) use ($slugs): void {
                        $fallback->whereIn('city_code', $slugs)
                            ->where(function ($noPref): void {
                                $noPref->whereDoesntHave('notificationPreference')
                                    ->orWhereHas('notificationPreference', fn ($p) => $p->whereNull('preferred_city'));
                            });
                    });
            });
        }

        if (filled($targetLanguage)) {
            $lang = strtolower(trim($targetLanguage));
            $defaultLang = (string) config('smart_notifications.default_language', 'ar');
            $query->where(function ($q) use ($lang, $defaultLang): void {
                $q->whereHas('notificationPreference', fn ($p) => $p->where('language', $lang));
                if ($lang === $defaultLang) {
                    $q->orWhereDoesntHave('notificationPreference');
                }
            });
        }

        if ($targetSegment === 'active') {
            $query->whereHas('notificationPreference', fn ($p) => $p->where('last_active_at', '>=', now()->subDays(7)));
        } elseif ($targetSegment === 'cooling') {
            $query->whereHas('notificationPreference', fn ($p) => $p
                ->where('last_active_at', '<', now()->subDays(7))
                ->where('last_active_at', '>=', now()->subDays(30)));
        } elseif ($targetSegment === 'dormant') {
            $query->where(function ($q): void {
                $q->whereDoesntHave('notificationPreference')
                    ->orWhereHas('notificationPreference', fn ($p) => $p
                        ->whereNull('last_active_at')
                        ->orWhere('last_active_at', '<', now()->subDays(30)));
            });
        }

        return $query;
    }
}
