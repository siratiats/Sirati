<?php

namespace App\Services\Notifications;

use App\Jobs\SendPlannedNotificationJob;
use App\Models\NotificationDecision;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class DailyNotificationPlanner
{
    public function __construct(
        private readonly DailyNotificationCandidateService $candidates,
        private readonly NotificationPolicyService $policy,
        private readonly NotificationPreferenceService $preferences,
    ) {}

    /**
     * @return array{planned: int, skipped: int, scanned: int}
     */
    public function run(int $chunkSize = 100): array
    {
        $planned = 0;
        $skipped = 0;
        $scanned = 0;

        if (! config('smart_notifications.enabled')) {
            Log::info('[SmartNotifications] Planner skipped — feature disabled.');

            return compact('planned', 'skipped', 'scanned');
        }

        // Lookup sets (jobs, education, job-title taxonomy) are memoized for the
        // duration of a run. Drop anything held over from a previous run in a
        // long-lived worker so this run sees current content.
        $this->candidates->flushLookupCaches();

        User::query()
            ->whereHas('fcmTokens', fn ($q) => $q->where('is_active', true))
            ->orderBy('id')
            ->chunkById($chunkSize, function ($users) use (&$planned, &$skipped, &$scanned) {
                foreach ($users as $user) {
                    $scanned++;
                    $result = $this->planForUser($user);
                    if ($result === 'planned') {
                        $planned++;
                    } else {
                        $skipped++;
                    }
                }
            });

        Log::info('[SmartNotifications] Planner finished', compact('planned', 'skipped', 'scanned'));

        return compact('planned', 'skipped', 'scanned');
    }

    /**
     * Denial reasons specific to an individual rule/candidate — planner continues
     * to the next candidate in priority order instead of starving lower-priority rules.
     *
     * @var list<string>
     */
    private const PER_RULE_DENIAL_REASONS = [
        'general_tips_disabled',
        'city_digest_disabled',
        'backoff_paused',
        'rule_cooldown',
        'already_planned_today',
    ];

    public function planForUser(User $user): string
    {
        $preference = $this->preferences->forUser($user);
        $candidates = $this->candidates->candidatesForUser($user);

        if ($candidates === []) {
            return 'skipped';
        }

        $recent = NotificationDecision::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays(14))
            ->get();

        foreach ($candidates as $candidate) {
            $evaluation = $this->policy->evaluate($user, $preference, $candidate, $recent);

            if (! ($evaluation['allowed'] ?? false)) {
                $reason = $evaluation['reason'] ?? null;
                if (in_array($reason, self::PER_RULE_DENIAL_REASONS, true)) {
                    continue;
                }

                // User-wide denial (opted_out, quiet_hours, daily_cap, weekly_cap, etc.) — short-circuit.
                return 'skipped';
            }

            $decision = NotificationDecision::query()->create([
                'user_id' => $user->id,
                'source' => NotificationDecision::SOURCE_PLANNER,
                'rule_key' => $candidate->ruleKey,
                'template_key' => $candidate->templateKey,
                'context' => array_merge($candidate->context, [
                    'type' => $candidate->type,
                    'action_type' => $candidate->actionType,
                    'action_url' => $candidate->actionUrl,
                    'language' => $preference->language,
                ]),
                'idempotency_key' => $evaluation['idempotency_key'],
                'scheduled_for' => $evaluation['scheduled_for'],
                'status' => 'queued',
                'queued_at' => now(),
            ]);

            SendPlannedNotificationJob::dispatch($decision->id);

            return 'planned';
        }

        return 'skipped';
    }
}
