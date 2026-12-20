<?php

namespace App\Jobs;

use App\Models\NotificationDecision;
use App\Services\ErrorReporter;
use App\Services\FirebaseNotificationService;
use App\Services\Notifications\NotificationPreferenceService;
use App\Services\Notifications\NotificationTemplateService;
use App\Support\DailyNotificationCandidate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers a single planned smart-notification decision.
 *
 * Tries once only: retries would risk duplicate in-app rows if create
 * succeeded but FCM failed mid-flight. Failures are marked on the decision.
 */
class SendPlannedNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(private readonly int $decisionId) {}

    public function handle(
        FirebaseNotificationService $firebase,
        NotificationTemplateService $templates,
    ): void {
        $decision = NotificationDecision::query()->find($this->decisionId);
        if ($decision === null) {
            return;
        }

        if (! in_array($decision->status, ['queued', 'planned'], true)) {
            return;
        }

        $user = $decision->user;
        if ($user === null) {
            $decision->forceFill([
                'status' => 'failed',
                'skip_reason' => 'user_missing',
                'failed_at' => now(),
            ])->save();

            return;
        }

        $context = is_array($decision->context) ? $decision->context : [];
        $candidate = new DailyNotificationCandidate(
            ruleKey: $decision->rule_key,
            templateKey: $decision->template_key,
            type: (string) ($context['type'] ?? 'info'),
            actionType: (string) ($context['action_type'] ?? 'screen'),
            actionUrl: (string) ($context['action_url'] ?? 'notifications'),
            context: $context,
        );

        $language = (string) ($context['language'] ?? config('smart_notifications.default_language', 'ar'));
        $text = $templates->text($candidate, $language);
        $copy = ['title' => $text->title($language), 'body' => $text->body($language)];

        $notification = null;
        $delivered = false;

        try {
            $notification = $user->mobileNotifications()->create([
                'type' => $candidate->type,
                ...$text->attributes($language),
                'action_type' => $candidate->actionType,
                'action_url' => $candidate->actionUrl,
            ]);

            $channelId = isset($context['channel_id']) && is_string($context['channel_id'])
                ? $context['channel_id']
                : match ($decision->rule_key) {
                    'matching_job', 'smart_job_alert' => 'sirati_job_alerts',
                    'city_daily_digest' => 'sirati_city_digest',
                    default => 'sirati_general_tips',
                };

            $payloadData = array_filter([
                'type' => $candidate->type,
                'notification_id' => (string) $notification->id,
                'decision_id' => (string) $decision->id,
                'rule_key' => $decision->rule_key,
                'action_type' => $candidate->actionType,
                'action_url' => $candidate->actionUrl,
                'city' => isset($context['city']) && is_string($context['city']) ? $context['city'] : null,
                'channel_id' => $channelId,
                'job_id' => isset($context['job_id']) ? (string) $context['job_id'] : null,
                'match_percent' => isset($context['match_percent']) && is_numeric($context['match_percent'])
                    ? (string) ((int) $context['match_percent'])
                    : null,
            ], static fn ($value) => $value !== null);

            $result = $firebase->sendToUser(
                $user,
                $copy['title'],
                $copy['body'],
                $payloadData,
            );

            $successes = (int) ($result['successes'] ?? 0);
            $delivered = $successes > 0;

            if ($delivered) {
                NotificationDecision::query()
                    ->whereKey($decision->id)
                    ->whereIn('status', ['queued', 'planned'])
                    ->update([
                        'mobile_notification_id' => $notification->id,
                        'status' => 'accepted',
                        'accepted_at' => now(),
                        'failed_at' => null,
                        'skip_reason' => null,
                    ]);

                NotificationDecision::query()
                    ->whereKey($decision->id)
                    ->whereNull('mobile_notification_id')
                    ->update(['mobile_notification_id' => $notification->id]);
            } else {
                app(ErrorReporter::class)->captureNotificationFailure(
                    new \RuntimeException('FCM returned no successful deliveries.'),
                    'planned_notification_delivery_failed',
                    $user->id,
                );

                $notification->delete();

                NotificationDecision::query()
                    ->whereKey($decision->id)
                    ->whereIn('status', ['queued', 'planned'])
                    ->update([
                        'mobile_notification_id' => null,
                        'status' => 'failed',
                        'accepted_at' => null,
                        'failed_at' => now(),
                        'skip_reason' => 'fcm_no_success',
                    ]);
            }
        } catch (Throwable $exception) {
            if ($notification !== null && $notification->exists) {
                $notification->delete();
            }

            app(ErrorReporter::class)->captureNotificationFailure(
                $exception,
                'planned_notification_send_failed',
                $user->id,
            );

            Log::error('[SmartNotifications] Send failed', [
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
                    'failed_at' => now(),
                    'skip_reason' => 'send_exception',
                ]);
        }

        if ($delivered) {
            try {
                app(NotificationPreferenceService::class)->recordPushSent($user);
            } catch (Throwable $prefException) {
                Log::warning('[SmartNotifications] Failed to record push sent', [
                    'decision_id' => $decision->id,
                    'user_id' => $user->id,
                    'error' => $prefException->getMessage(),
                ]);
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[SmartNotifications] Job failed permanently', [
            'decision_id' => $this->decisionId,
            'error' => $exception->getMessage(),
        ]);

        NotificationDecision::query()
            ->where('id', $this->decisionId)
            ->whereIn('status', ['queued', 'planned'])
            ->update([
                'status' => 'failed',
                'failed_at' => now(),
                'skip_reason' => 'job_failed',
            ]);
    }
}
