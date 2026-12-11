<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAdmin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SendNotificationRequest;
use App\Jobs\SendBulkNotificationJob;
use App\Models\JobTitle;
use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\User;
use App\Models\UserFcmToken;
use App\Services\AtsScoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class NotificationController extends Controller
{
    use AuthorizesAdmin;

    /** Dispatch user IDs to bulk-send jobs in batches of this size. */
    private const NOTIFICATION_CHUNK = 500;

    /** A 'sending' campaign with no processed chunks after this long looks stalled. */
    private const CAMPAIGN_STALLED_MINUTES = 3;

    public function index(Request $request)
    {
        $this->authorizeAdmin($request);

        // Campaigns still 'sending' well past dispatch with no chunk processed
        // usually mean the queue worker isn't running — surface that to the admin.
        $stalledCampaigns = NotificationCampaign::where('status', 'sending')
            ->where('chunks_completed', 0)
            ->where('created_at', '<', now()->subMinutes(self::CAMPAIGN_STALLED_MINUTES))
            ->latest()
            ->get(['id', 'title', 'created_at']);

        return view('admin.notifications', [
            'campaigns' => NotificationCampaign::latest()
                ->paginate(15, ['*'], 'campaigns_page')
                ->withQueryString(),
            'stalledCampaigns' => $stalledCampaigns,
            'stalledAfterMinutes' => self::CAMPAIGN_STALLED_MINUTES,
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

        $count = $this->recipientQuery(
            audience: $validated['audience'],
            emails: $validated['emails'] ?? null,
            jobTitleIds: array_map('intval', $validated['job_title_ids'] ?? []),
            category: $validated['job_title_category'] ?? null,
        )->count();

        return response()->json(['count' => $count]);
    }

    public function send(SendNotificationRequest $request)
    {
        $this->authorizeAdmin($request);

        $validated = $request->validated();

        $isTest = ($validated['mode'] ?? 'send') === 'test';

        // A test send targets only the signed-in admin's own device(s).
        $query = $isTest
            ? User::whereKey($request->user()->id)
                ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            : $this->recipientQuery(
                audience: $validated['audience'],
                emails: $validated['emails'] ?? null,
                jobTitleIds: array_map('intval', $validated['job_title_ids'] ?? []),
                category: $validated['job_title_category'] ?? null,
            );

        $userIds = $query->pluck('id')->all();

        if ($userIds === []) {
            $reason = $isTest
                ? 'Your admin account has no active device — open the app and sign in first.'
                : 'No reachable users matched — nothing was queued.';

            return redirect()->route('admin.notifications.index')->with('status', $reason);
        }

        $campaign = NotificationCampaign::create([
            'title' => $validated['title'],
            'body' => $validated['body'],
            'type' => $validated['type'] ?: 'info',
            'action_type' => $validated['action_type'] ?? null,
            'action_url' => $validated['action_url'] ?: null,
            'audience' => $isTest ? 'test' : $validated['audience'],
            'sent_by' => $request->user()->email,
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
    ) {
        $query = User::whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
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

        return $query;
    }
}
