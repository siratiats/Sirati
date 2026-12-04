<?php

namespace App\Services\Notifications;

use App\Jobs\SendPushNotificationJob;
use App\Models\JobNews;
use App\Models\NotificationDecision;
use App\Models\User;
use Carbon\Carbon;

/**
 * Dispatches targeted, high-match smart job alerts when new Saudi jobs are published.
 *
 * Enforces:
 * - Global smart_notifications.enabled toggle
 * - Smart match percentage threshold (config smart_notifications.smart_job_alert_min_percent)
 * - Cross-channel deduplication (never notifies a user twice for the same JobNews ID)
 * - NotificationPreference opt-in, quiet hours, daily smart-alert cap, min gap, and weekly cap
 * - Per-batch flood guard (at most 1 alert per user per aggregation run)
 */
class SmartJobAlertService
{
    /**
     * Set of user IDs already notified during the current aggregation batch.
     *
     * @var array<int, bool>
     */
    private array $notifiedUsersInBatch = [];

    public function __construct(
        private readonly SmartJobMatchScorer $scorer,
        private readonly NotificationPolicyService $policy,
        private readonly NotificationPreferenceService $preferences,
        private readonly NotificationTemplateService $templates,
    ) {}

    public function resetBatch(): void
    {
        $this->notifiedUsersInBatch = [];
        $this->scorer->flushCaches();
    }

    /**
     * Notify eligible users whose match score for $job meets the smart threshold.
     *
     * @return array{sent: int, skipped: int}
     */
    public function notifyForJob(JobNews $job, ?Carbon $now = null): array
    {
        $sent = 0;
        $skipped = 0;

        if (! config('smart_notifications.enabled') || ! $job->is_published) {
            return compact('sent', 'skipped');
        }

        $now = $now?->copy() ?? now();
        $minPercent = (int) config('smart_notifications.smart_job_alert_min_percent', 75);
        $maxRecipients = (int) config('smart_notifications.smart_job_alert_max_recipients_per_job', 100);

        $usersQuery = User::query()
            ->whereNotNull('email_verified_at')
            ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            ->with('jobTitle');

        if ($job->job_title_id !== null) {
            $usersQuery->where(function ($q) use ($job) {
                $q->where('job_title_id', $job->job_title_id)
                    ->orWhereNotNull('job_title_other')
                    ->orWhereHas('cvAnalyses')
                    ->orWhereHas('generatedCvs');
            });
        } else {
            $usersQuery->where(function ($q) {
                $q->whereNotNull('job_title_id')
                    ->orWhereNotNull('job_title_other')
                    ->orWhereHas('cvAnalyses')
                    ->orWhereHas('generatedCvs');
            });
        }

        $users = $usersQuery->limit($maxRecipients)->get();

        foreach ($users as $user) {
            if (isset($this->notifiedUsersInBatch[$user->id])) {
                $skipped++;
                continue;
            }

            $preference = $this->preferences->forUser($user);

            $recentDecisions = NotificationDecision::query()
                ->where('user_id', $user->id)
                ->where('created_at', '>=', $now->copy()->subDays(7))
                ->get();

            $evaluation = $this->policy->evaluateSmartJobAlert($user, $preference, $recentDecisions, $now);
            if (! ($evaluation['allowed'] ?? false)) {
                $skipped++;
                continue;
            }

            if ($this->scorer->hasUserBeenNotifiedForJob($user, (int) $job->id)) {
                $skipped++;
                continue;
            }

            $match = $this->scorer->score($user, $job);
            if ($match['match_percent'] < $minPercent) {
                $skipped++;
                continue;
            }

            $actionUrl = $this->scorer->jobActionUrl((int) $job->id);
            $idempotencyKey = "realtime_job:{$user->id}:{$job->id}";

            $text = $this->templates->smartJobAlert(
                (string) $job->title,
                $job->company,
                $match['match_percent'],
            );
            $language = $preference->language ?? config('smart_notifications.default_language', 'ar');
            $title = $text->title($language);
            $body = $text->body($language);

            // Atomic across concurrent workers via unique idempotency_key.
            $decision = NotificationDecision::query()->createOrFirst([
                'idempotency_key' => $idempotencyKey,
            ], [
                'user_id' => $user->id,
                'rule_key' => 'matching_job',
                'template_key' => 'matching_job',
                'context' => [
                    'type' => 'job_match',
                    'job_id' => (string) $job->id,
                    'job_title' => $job->title,
                    'company' => $job->company,
                    'match_percent' => $match['match_percent'],
                    'action_type' => 'screen',
                    'action_url' => $actionUrl,
                    'language' => $language,
                ],
                'scheduled_for' => $now,
                'status' => 'queued',
                'queued_at' => $now,
            ]);

            if (! $decision->wasRecentlyCreated) {
                $skipped++;
                continue;
            }

            $this->notifiedUsersInBatch[$user->id] = true;
            $sent++;

            SendPushNotificationJob::dispatch(
                userId: $user->id,
                title: $title,
                body: $body,
                type: 'job_match',
                actionType: 'screen',
                actionUrl: $actionUrl,
                data: [
                    'type' => 'job_match',
                    'job_id' => (string) $job->id,
                    'match_percent' => (string) $match['match_percent'],
                    'action_url' => $actionUrl,
                    'decision_id' => (string) $decision->id,
                ],
                text: $text->toArray(),
            );
        }

        return compact('sent', 'skipped');
    }
}
