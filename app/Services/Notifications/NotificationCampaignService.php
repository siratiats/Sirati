<?php

namespace App\Services\Notifications;

use App\Jobs\DispatchNotificationCampaignJob;
use App\Models\MobileNotification;
use App\Models\NotificationCampaign;
use App\Models\NotificationDecision;
use App\Models\User;
use App\Services\ErrorReporter;
use App\Services\FirebaseNotificationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Unified per-user campaign dispatcher.
 *
 * Never uses FCM Topics: every recipient goes through NotificationPolicyService,
 * gets a NotificationDecision (source = 'campaign', campaign_id) and an in-app
 * MobileNotification mirror so quiet hours, timezone, 3h activity guard, unified
 * 1/day ledger, backoff, and open attribution work consistently.
 */
class NotificationCampaignService
{
    public function __construct(
        private readonly NotificationPolicyService $policy,
        private readonly NotificationPreferenceService $preferences,
        private readonly FirebaseNotificationService $firebase,
        private readonly CityInferenceService $cityInference,
    ) {}

    /**
     * Build the eligible audience query for a campaign (verified + active FCM token).
     *
     * @return Builder<User>
     */
    public function audienceQuery(
        ?string $targetCity = null,
        ?string $targetLanguage = null,
        string $targetSegment = 'all',
        ?Carbon $now = null,
    ): Builder {
        $now = $now?->copy() ?? now();

        $query = User::query()
            ->whereNotNull('email_verified_at')
            ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            ->whereDoesntHave('notificationPreference', fn ($q) => $q->where('enabled', false));

        if (filled($targetCity)) {
            // Accept Arabic / free-form admin input (e.g. 'الرياض') by normalising to the canonical slug first.
            $canonicalCity = $this->cityInference->resolveRaw((string) $targetCity) ?? (string) $targetCity;
            $slugs = $this->cityInference->equivalentSlugs($canonicalCity);
            $query->where(function (Builder $q) use ($slugs): void {
                $q->whereHas('notificationPreference', fn ($p) => $p->whereIn('preferred_city', $slugs))
                    ->orWhere(function (Builder $fallback) use ($slugs): void {
                        $fallback->whereIn('city_code', $slugs)
                            ->where(function (Builder $noPref): void {
                                $noPref->whereDoesntHave('notificationPreference')
                                    ->orWhereHas('notificationPreference', fn ($p) => $p->whereNull('preferred_city'));
                            });
                    });
            });
        }

        if (filled($targetLanguage)) {
            $lang = strtolower(trim((string) $targetLanguage));
            $defaultLang = (string) config('smart_notifications.default_language', 'ar');
            $query->where(function (Builder $q) use ($lang, $defaultLang): void {
                $q->whereHas('notificationPreference', fn ($p) => $p->where('language', $lang));
                if ($lang === $defaultLang) {
                    $q->orWhereDoesntHave('notificationPreference');
                }
            });
        }

        if ($targetSegment === 'active') {
            $query->whereHas('notificationPreference', fn ($p) => $p->where('last_active_at', '>=', $now->copy()->subDays(7)));
        } elseif ($targetSegment === 'cooling') {
            $query->whereHas('notificationPreference', fn ($p) => $p
                ->where('last_active_at', '<', $now->copy()->subDays(7))
                ->where('last_active_at', '>=', $now->copy()->subDays(30)));
        } elseif ($targetSegment === 'dormant') {
            $query->where(function (Builder $q) use ($now): void {
                $q->whereDoesntHave('notificationPreference')
                    ->orWhereHas('notificationPreference', fn ($p) => $p
                        ->whereNull('last_active_at')
                        ->orWhere('last_active_at', '<', $now->copy()->subDays(30)));
            });
        }

        return $query;
    }

    public function estimateAudienceCount(
        ?string $targetCity = null,
        ?string $targetLanguage = null,
        string $targetSegment = 'all',
        ?Carbon $now = null,
    ): int {
        return $this->audienceQuery($targetCity, $targetLanguage, $targetSegment, $now)->count();
    }

    public function dispatch(NotificationCampaign $campaign): void
    {
        $estimated = $this->estimateAudienceCount(
            targetCity: $campaign->target_city,
            targetLanguage: $campaign->target_language,
            targetSegment: $campaign->target_segment ?: 'all',
        );

        $campaign->forceFill([
            'status' => NotificationCampaign::STATUS_QUEUED,
            'recipients_queued' => $estimated,
        ])->save();

        DispatchNotificationCampaignJob::dispatch($campaign->id);
    }

    /**
     * Execute per-user policy evaluation, decision logging, inbox mirroring, and push delivery.
     *
     * @return array{sent: int, skipped: int}
     */
    public function processCampaign(NotificationCampaign $campaign, ?Carbon $now = null): array
    {
        $now = $now?->copy() ?? now();
        $sent = 0;
        $skipped = 0;

        $campaign->forceFill(['status' => NotificationCampaign::STATUS_SENDING])->save();

        $deepLinkType = (string) ($campaign->deep_link_type ?: 'jobs');
        $payloadExtra = is_array($campaign->deep_link_payload) ? $campaign->deep_link_payload : [];
        $targetCity = isset($payloadExtra['city']) && filled($payloadExtra['city'])
            ? (string) $payloadExtra['city']
            : ($campaign->target_city ?: null);

        [$actionType, $actionUrl] = $this->resolveAction($deepLinkType, $targetCity, $campaign->action_type, $campaign->action_url);
        $channelId = $deepLinkType === 'jobs' ? 'sirati_city_digest' : 'sirati_general_tips';

        $this->audienceQuery(
            targetCity: $campaign->target_city,
            targetLanguage: $campaign->target_language,
            targetSegment: $campaign->target_segment ?: 'all',
            now: $now,
        )
            ->orderBy('id')
            ->chunkById(100, function (Collection $users) use (
                $campaign,
                $now,
                $deepLinkType,
                $payloadExtra,
                $targetCity,
                $actionType,
                $actionUrl,
                $channelId,
                &$sent,
                &$skipped,
            ): void {
                $userIds = $users->pluck('id')->all();
                $recentByUser = NotificationDecision::query()
                    ->whereIn('user_id', $userIds)
                    ->where('created_at', '>=', $now->copy()->subDays(14))
                    ->get()
                    ->groupBy('user_id');

                $chunkSent = 0;
                $chunkSkipped = 0;
                $chunkCompleted = false;

                try {
                    foreach ($users as $user) {
                        $idempotencyKey = "campaign:{$campaign->id}:user:{$user->id}";
                        if (NotificationDecision::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                            $skipped++;
                            $chunkSkipped++;

                            continue;
                        }

                        $preference = $this->preferences->forUser($user);
                        $recent = $recentByUser->get($user->id, collect());

                        $evaluation = $this->policy->evaluateCampaign(
                            user: $user,
                            preference: $preference,
                            recentDecisions: $recent,
                            urgentBypassQuietHours: (bool) $campaign->urgent_bypass_quiet_hours,
                            now: $now,
                            assumeActiveToken: true,
                        );

                        if (! ($evaluation['allowed'] ?? false)) {
                            $skipped++;
                            $chunkSkipped++;

                            continue;
                        }

                        $language = (string) ($preference->language ?: config('smart_notifications.default_language', 'ar'));
                        $copy = $campaign->copyForLanguage($language);

                        try {
                            $decision = NotificationDecision::query()->create([
                                'user_id' => $user->id,
                                'source' => NotificationDecision::SOURCE_CAMPAIGN,
                                'campaign_id' => $campaign->id,
                                'rule_key' => 'campaign',
                                'template_key' => 'campaign',
                                'context' => array_filter([
                                    'campaign_id' => $campaign->id,
                                    'type' => $deepLinkType,
                                    'city' => $targetCity,
                                    'action_type' => $actionType,
                                    'action_url' => $actionUrl,
                                    'language' => $language,
                                    'channel_id' => $channelId,
                                ], static fn ($value) => $value !== null),
                                'idempotency_key' => $idempotencyKey,
                                'scheduled_for' => $now,
                                'status' => 'queued',
                                'queued_at' => $now,
                            ]);
                        } catch (UniqueConstraintViolationException) {
                            $skipped++;
                            $chunkSkipped++;

                            continue;
                        }

                        $data = array_filter(array_merge($payloadExtra, [
                            'type' => $deepLinkType,
                            'decision_id' => (string) $decision->id,
                            'campaign_id' => (string) $campaign->id,
                            'city' => $targetCity,
                            'channel_id' => $channelId,
                        ]), static fn ($value) => $value !== null);

                        $delivered = false;
                        $notificationId = null;

                        try {
                            $result = $this->firebase->createAndSendToUser(
                                user: $user,
                                title: $copy['title'],
                                body: $copy['body'],
                                type: $deepLinkType,
                                actionType: $actionType,
                                actionUrl: $actionUrl,
                                data: $data,
                            );

                            $delivered = (int) ($result['successes'] ?? 0) > 0;
                            $notificationId = isset($result['notification_id']) ? (int) $result['notification_id'] : null;

                            if ($delivered) {
                                NotificationDecision::query()
                                    ->whereKey($decision->id)
                                    ->whereIn('status', ['queued', 'planned'])
                                    ->update([
                                        'mobile_notification_id' => $notificationId,
                                        'status' => 'accepted',
                                        'accepted_at' => $now,
                                        'failed_at' => null,
                                        'skip_reason' => null,
                                    ]);

                                if ($notificationId !== null) {
                                    NotificationDecision::query()
                                        ->whereKey($decision->id)
                                        ->whereNull('mobile_notification_id')
                                        ->update(['mobile_notification_id' => $notificationId]);
                                }

                                $sent++;
                                $chunkSent++;
                            } else {
                                if ($notificationId !== null) {
                                    MobileNotification::query()->whereKey($notificationId)->delete();
                                }

                                NotificationDecision::query()
                                    ->whereKey($decision->id)
                                    ->whereIn('status', ['queued', 'planned'])
                                    ->update([
                                        'mobile_notification_id' => null,
                                        'status' => 'failed',
                                        'accepted_at' => null,
                                        'failed_at' => $now,
                                        'skip_reason' => 'fcm_no_success',
                                    ]);

                                $skipped++;
                                $chunkSkipped++;
                            }
                        } catch (Throwable $exception) {
                            if ($notificationId !== null) {
                                MobileNotification::query()->whereKey($notificationId)->delete();
                            }

                            app(ErrorReporter::class)->captureNotificationFailure(
                                $exception,
                                'campaign_notification_send_failed',
                                $user->id,
                            );

                            Log::error('[NotificationCampaign] Send failed', [
                                'campaign_id' => $campaign->id,
                                'decision_id' => $decision->id,
                                'user_id' => $user->id,
                                'error' => $exception->getMessage(),
                            ]);

                            NotificationDecision::query()
                                ->whereKey($decision->id)
                                ->whereIn('status', ['queued', 'planned'])
                                ->update([
                                    'mobile_notification_id' => null,
                                    'status' => 'failed',
                                    'failed_at' => $now,
                                    'skip_reason' => 'send_exception',
                                ]);

                            $skipped++;
                            $chunkSkipped++;
                        }

                        if ($delivered) {
                            try {
                                $this->preferences->recordPushSent($user);
                            } catch (Throwable $prefException) {
                                Log::warning('[NotificationCampaign] Failed to record push sent', [
                                    'campaign_id' => $campaign->id,
                                    'decision_id' => $decision->id,
                                    'user_id' => $user->id,
                                    'error' => $prefException->getMessage(),
                                ]);
                            }
                        }
                    }

                    $chunkCompleted = true;
                } finally {
                    if ($chunkSent > 0 || $chunkSkipped > 0 || $chunkCompleted) {
                        NotificationCampaign::query()
                            ->whereKey($campaign->id)
                            ->update([
                                'sent_count' => DB::raw('sent_count + '.(int) $chunkSent),
                                'delivered' => DB::raw('delivered + '.(int) $chunkSent),
                                'skipped_count' => DB::raw('skipped_count + '.(int) $chunkSkipped),
                                'chunks_completed' => DB::raw('chunks_completed + '.($chunkCompleted ? 1 : 0)),
                            ]);
                    }
                }
            });

        $campaign->refresh();
        $campaign->forceFill([
            'status' => NotificationCampaign::STATUS_SENT,
            'sent_at' => $now,
        ])->save();

        return compact('sent', 'skipped');
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function resolveAction(
        string $deepLinkType,
        ?string $targetCity,
        ?string $fallbackActionType,
        ?string $fallbackActionUrl,
    ): array {
        $normalizedFallbackType = $fallbackActionType !== null ? strtolower(trim($fallbackActionType)) : null;
        $normalizedFallbackUrl = $fallbackActionUrl !== null ? trim($fallbackActionUrl) : null;

        // An explicit admin-provided destination (external url or in-app screen) always wins over
        // the deep-link-type default route.
        if (in_array($normalizedFallbackType, ['url', 'screen'], true) && filled($normalizedFallbackUrl)) {
            return [$normalizedFallbackType, $normalizedFallbackUrl];
        }

        return match ($deepLinkType) {
            'jobs' => ['screen', $targetCity !== null ? 'jobs?city='.$targetCity : 'jobs'],
            'improve_cv' => ['screen', 'create-cv'],
            'ats_scan' => ['screen', 'cv-analysis'],
            'home' => ['screen', 'home'],
            'notifications' => ['notifications', null],
            default => [$fallbackActionType ?: 'screen', $fallbackActionUrl ?: 'notifications'],
        };
    }
}
