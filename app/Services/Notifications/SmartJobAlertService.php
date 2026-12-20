<?php

namespace App\Services\Notifications;

use App\Jobs\SendPushNotificationJob;
use App\Models\JobNews;
use App\Models\NotificationDecision;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Services\Jobs\SaudiCities;
use Carbon\Carbon;
use Illuminate\Support\Collection;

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

    /**
     * Batch-scoped cache of NotificationPreference keyed by user ID.
     *
     * @var array<int, NotificationPreference>
     */
    private array $preferenceCache = [];

    /**
     * Batch-scoped cache of 7-day NotificationDecisions keyed by user ID.
     *
     * @var array<int, Collection<int, NotificationDecision>>
     */
    private array $recentDecisionsCache = [];

    public function __construct(
        private readonly SmartJobMatchScorer $scorer,
        private readonly NotificationPolicyService $policy,
        private readonly NotificationPreferenceService $preferences,
        private readonly NotificationTemplateService $templates,
    ) {}

    /**
     * Render a stored city slug (e.g. 'hafar_albatin') as a display label; free text passes through.
     */
    private function localizedCityLabel(?string $city, string $language): ?string
    {
        if ($city === null || trim($city) === '') {
            return $city;
        }

        $slug = strtolower(trim($city));
        if (SaudiCities::label($slug) === null) {
            return $city;
        }

        if (str_starts_with(strtolower($language), 'en')) {
            return app(CityInferenceService::class)->cityLabels($slug)['en'];
        }

        return SaudiCities::label($slug);
    }

    public function resetBatch(): void
    {
        $this->notifiedUsersInBatch = [];
        $this->preferenceCache = [];
        $this->recentDecisionsCache = [];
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

        if ($maxRecipients <= 0) {
            return compact('sent', 'skipped');
        }

        $usersQuery = User::query()
            ->whereNotNull('email_verified_at')
            ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            ->with(['jobTitle', 'notificationPreference']);

        $jobCategory = is_string($job->category) ? strtolower(trim($job->category)) : '';
        $hasSpecificCategory = $jobCategory !== '' && $jobCategory !== 'general';

        // Only narrow by title/category when the job carries a real, specific signal. A 'general'
        // job with a title id would otherwise drop users who still match at >= the threshold.
        if ($job->job_title_id !== null && $hasSpecificCategory) {
            $usersQuery->where(function ($q) use ($job, $hasSpecificCategory, $jobCategory) {
                $q->where('job_title_id', $job->job_title_id)
                    ->orWhereNotNull('job_title_other')
                    ->orWhereHas('cvAnalyses')
                    ->orWhereHas('generatedCvs');

                if ($hasSpecificCategory) {
                    $q->orWhereHas('jobTitle', fn ($jt) => $jt->where('category', $jobCategory));
                }
            });
        } else {
            $usersQuery->where(function ($q) {
                $q->whereNotNull('job_title_id')
                    ->orWhereNotNull('job_title_other')
                    ->orWhereHas('cvAnalyses')
                    ->orWhereHas('generatedCvs');
            });
        }

        $usersQuery->chunkById(100, function (Collection $users) use (
            $job,
            $now,
            $minPercent,
            $maxRecipients,
            &$sent,
            &$skipped,
        ): bool {
            if ($sent >= $maxRecipients) {
                return false;
            }

            $this->warmRecentDecisionsCache($users, $now);

            foreach ($users as $user) {
                if ($sent >= $maxRecipients) {
                    return false;
                }

                if (isset($this->notifiedUsersInBatch[$user->id])) {
                    $skipped++;
                    continue;
                }

                $preference = $this->preferenceForUser($user);
                $recentDecisions = $this->recentDecisionsCache[$user->id] ?? collect();

                $evaluation = $this->policy->evaluateSmartJobAlert(
                    $user,
                    $preference,
                    $recentDecisions,
                    $now,
                    assumeActiveToken: true,
                );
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

                $language = (string) ($preference->language ?? config('smart_notifications.default_language', 'ar'));
                $cityLabel = $this->localizedCityLabel($job->city, $language);
                if (($cityLabel === null || trim($cityLabel) === '') && $job->location !== null) {
                    $loc = trim($job->location);
                    if ($loc !== '' && $loc !== 'المملكة العربية السعودية' && strcasecmp($loc, 'Saudi Arabia') !== 0) {
                        $cityLabel = $loc;
                    }
                }

                $text = NotificationTemplateService::categoryFieldLabel($job->category, $language) !== null
                    ? $this->templates->fieldJobAlertText(
                        (string) $job->title,
                        $job->category,
                        $job->company,
                        $cityLabel,
                        $language,
                    )
                    : $this->templates->smartJobAlert(
                        (string) $job->title,
                        $job->company,
                        $match['match_percent'],
                    );
                $title = $text->title($language);
                $body = $text->body($language);

                // Atomic across concurrent workers via unique idempotency_key.
                $decision = NotificationDecision::query()->createOrFirst([
                    'idempotency_key' => $idempotencyKey,
                ], [
                    'user_id' => $user->id,
                    'source' => NotificationDecision::SOURCE_SMART_JOB_ALERT,
                    'rule_key' => 'matching_job',
                    'template_key' => 'matching_job',
                    'context' => [
                        'type' => 'job_match',
                        'job_id' => (string) $job->id,
                        'job_title' => $job->title,
                        'company' => $job->company,
                        'category' => $job->category,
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
                    $this->scorer->recordNotifiedJob($user->id, (int) $job->id);
                    $skipped++;
                    continue;
                }

                $this->notifiedUsersInBatch[$user->id] = true;
                if (isset($this->recentDecisionsCache[$user->id])) {
                    $this->recentDecisionsCache[$user->id]->push($decision);
                }
                $this->scorer->recordNotifiedJob($user->id, (int) $job->id);
                $sent++;

                SendPushNotificationJob::dispatch(
                    userId: $user->id,
                    title: $title,
                    body: $body,
                    type: 'job_match',
                    actionType: 'screen',
                    actionUrl: $actionUrl,
                    data: array_filter([
                        'type' => 'job_match',
                        'job_id' => (string) $job->id,
                        'category' => $job->category !== null ? (string) $job->category : null,
                        'match_percent' => (string) $match['match_percent'],
                        'action_url' => $actionUrl,
                        'decision_id' => (string) $decision->id,
                        'channel_id' => 'sirati_job_alerts',
                    ], static fn ($value) => $value !== null),
                    text: $text->toArray(),
                );

                if ($sent >= $maxRecipients) {
                    return false;
                }
            }

            return true;
        });

        return compact('sent', 'skipped');
    }

    private function preferenceForUser(User $user): NotificationPreference
    {
        if (isset($this->preferenceCache[$user->id])) {
            return $this->preferenceCache[$user->id];
        }

        if ($user->relationLoaded('notificationPreference') && $user->notificationPreference !== null) {
            return $this->preferenceCache[$user->id] = $user->notificationPreference;
        }

        return $this->preferenceCache[$user->id] = $this->preferences->forUser($user);
    }

    /**
     * @param  Collection<int, User>  $users
     */
    private function warmRecentDecisionsCache(Collection $users, Carbon $now): void
    {
        $missingUserIds = [];

        foreach ($users as $user) {
            if (! isset($this->notifiedUsersInBatch[$user->id])
                && ! array_key_exists($user->id, $this->recentDecisionsCache)) {
                $missingUserIds[] = $user->id;
            }
        }

        if ($missingUserIds === []) {
            return;
        }

        $grouped = NotificationDecision::query()
            ->whereIn('user_id', $missingUserIds)
            ->where('created_at', '>=', $now->copy()->subDays(7))
            ->get()
            ->groupBy('user_id');

        foreach ($missingUserIds as $userId) {
            $this->recentDecisionsCache[$userId] = $grouped->get($userId, collect());
        }
    }
}
