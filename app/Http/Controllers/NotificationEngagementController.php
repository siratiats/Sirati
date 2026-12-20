<?php

namespace App\Http\Controllers;

use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationDecision;
use App\Services\I18n\ServerText;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NotificationEngagementController extends Controller
{
    public function __construct(
        private readonly NotificationPreferenceService $preferences,
    ) {}

    public function markOpened(Request $request, MobileNotification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);

        $validated = $request->validate([
            'decision_id' => ['nullable', 'integer'],
        ]);

        $notificationTransitioned = MobileNotification::query()
            ->whereKey($notification->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]) > 0;

        $decisionId = isset($validated['decision_id']) ? (int) $validated['decision_id'] : null;
        $decisionsOpened = $this->recordDecisionsOpened(
            userId: $request->user()->id,
            mobileNotificationId: $notification->id,
            decisionId: $decisionId,
        );

        if ($notificationTransitioned || $decisionsOpened > 0) {
            $this->preferences->recordNotificationOpened($request->user());
        }

        return response()->json([
            'message' => ServerText::t('serverNotificationsOpenRecorded'),
            'data' => [
                'notification_id' => $notification->id,
                'read_at' => $notification->fresh()->read_at?->toISOString(),
            ],
        ]);
    }

    public function reportActivity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'language' => ['nullable', 'string', Rule::in(['ar', 'en'])],
            'timezone_offset_minutes' => ['nullable', 'integer', 'between:-720,840'],
            'event' => ['nullable', 'string', 'max:60'],
            'decision_id' => ['nullable', 'integer'],
            'notification_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $updates = [];
        if (isset($validated['language'])) {
            $updates['language'] = $validated['language'];
        }
        if (isset($validated['timezone_offset_minutes'])) {
            $updates['timezone_offset_minutes'] = $validated['timezone_offset_minutes'];
        }

        if ($updates !== []) {
            $this->preferences->update($user, $updates);
        }

        $decisionId = isset($validated['decision_id']) ? (int) $validated['decision_id'] : null;
        $notificationId = isset($validated['notification_id']) ? (int) $validated['notification_id'] : null;

        if ($decisionId !== null || $notificationId !== null) {
            $notificationTransitioned = false;
            if ($notificationId !== null) {
                $notificationTransitioned = MobileNotification::query()
                    ->whereKey($notificationId)
                    ->where('user_id', $user->id)
                    ->whereNull('read_at')
                    ->update(['read_at' => now()]) > 0;
            }

            $decisionsOpened = $this->recordDecisionsOpened(
                userId: $user->id,
                mobileNotificationId: $notificationId,
                decisionId: $decisionId,
            );

            $preference = ($notificationTransitioned || $decisionsOpened > 0)
                ? $this->preferences->recordNotificationOpened($user)
                : $this->preferences->touchActivity($user);
        } else {
            $preference = $this->preferences->touchActivity($user);
        }

        return response()->json([
            'message' => ServerText::t('serverNotificationsActivityRecorded'),
            'data' => $this->preferences->toArray($preference),
        ]);
    }

    public function reportConversion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'conversion_type' => [
                'required',
                'string',
                Rule::in([
                    'analysis_started',
                    'analysis_completed',
                    'cv_generated',
                    'job_viewed',
                    'education_viewed',
                ]),
            ],
            'decision_id' => ['nullable', 'integer'],
            'notification_id' => ['nullable', 'integer'],
        ]);

        $userId = $request->user()->id;
        $query = NotificationDecision::query()
            ->where('user_id', $userId)
            ->whereIn('status', ['queued', 'accepted', 'opened']);

        if (! empty($validated['decision_id'])) {
            $query->where('id', $validated['decision_id']);
        } elseif (! empty($validated['notification_id'])) {
            $query->where('mobile_notification_id', $validated['notification_id']);
        } else {
            $query->whereIn('status', ['accepted', 'opened'])
                ->whereNull('converted_at')
                ->where('created_at', '>=', now()->subDays(7))
                ->latest('id')
                ->limit(1);
        }

        $decision = $query->first();
        $converted = false;

        if ($decision !== null && $decision->converted_at === null) {
            $now = now();

            $openedAndConverted = NotificationDecision::query()
                ->whereKey($decision->id)
                ->whereNull('converted_at')
                ->whereNull('opened_at')
                ->whereIn('status', ['queued', 'accepted'])
                ->update([
                    'opened_at' => $now,
                    'converted_at' => $now,
                    'conversion_type' => $validated['conversion_type'],
                    'status' => 'converted',
                ]);

            if ($openedAndConverted > 0) {
                $converted = true;
                if ($decision->campaign_id !== null) {
                    NotificationCampaign::query()
                        ->whereKey($decision->campaign_id)
                        ->increment('opened_count', $openedAndConverted);
                }
            } else {
                $alreadyOpenedConverted = NotificationDecision::query()
                    ->whereKey($decision->id)
                    ->whereNull('converted_at')
                    ->whereNotNull('opened_at')
                    ->whereIn('status', ['queued', 'accepted', 'opened'])
                    ->update([
                        'converted_at' => $now,
                        'conversion_type' => $validated['conversion_type'],
                        'status' => 'converted',
                    ]);

                $converted = $alreadyOpenedConverted > 0;
            }
        }

        if ($converted) {
            $this->preferences->recordNotificationOpened($request->user());
        }

        return response()->json([
            'message' => ServerText::t('serverNotificationsConversionRecorded'),
            'data' => [
                'decision_id' => $decision?->id,
                'conversion_type' => $validated['conversion_type'],
            ],
        ]);
    }

    private function recordDecisionsOpened(
        int $userId,
        ?int $mobileNotificationId,
        ?int $decisionId,
    ): int {
        $query = NotificationDecision::query()
            ->where('user_id', $userId)
            ->whereNull('opened_at')
            ->whereIn('status', ['queued', 'accepted']);

        if ($mobileNotificationId !== null && $decisionId !== null) {
            $query->where(function ($q) use ($mobileNotificationId, $decisionId): void {
                $q->where('mobile_notification_id', $mobileNotificationId)
                    ->orWhere('id', $decisionId);
            });
        } elseif ($mobileNotificationId !== null) {
            $query->where('mobile_notification_id', $mobileNotificationId);
        } elseif ($decisionId !== null) {
            $query->where('id', $decisionId);
        } else {
            return 0;
        }

        $decisions = $query->get(['id', 'campaign_id']);
        if ($decisions->isEmpty()) {
            return 0;
        }

        $now = now();
        $totalOpened = 0;

        foreach ($decisions->groupBy('campaign_id') as $group) {
            $affected = NotificationDecision::query()
                ->whereIn('id', $group->pluck('id')->all())
                ->whereNull('opened_at')
                ->whereIn('status', ['queued', 'accepted'])
                ->update([
                    'opened_at' => $now,
                    'status' => 'opened',
                ]);

            $totalOpened += $affected;

            $campaignId = $group->first()?->campaign_id;
            if ($affected > 0 && $campaignId !== null) {
                NotificationCampaign::query()
                    ->whereKey($campaignId)
                    ->increment('opened_count', $affected);
            }
        }

        return $totalOpened;
    }
}
