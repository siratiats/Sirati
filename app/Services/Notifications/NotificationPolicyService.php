<?php

namespace App\Services\Notifications;

use App\Models\NotificationDecision;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Support\DailyNotificationCandidate;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class NotificationPolicyService
{
    /**
     * Rules controlled by the `general_tips_enabled` preference toggle.
     *
     * @var list<string>
     */
    public const GENERAL_TIP_RULES = [
        'first_analysis',
        'low_ats_score',
        'analysis_to_cv',
        'stale_cv',
        'relevant_education',
        'daily_tip',
    ];

    /**
     * High-intent job alert rules that remain allowed even when backoff >= 10 pauses
     * digest & general tip notifications.
     *
     * @var list<string>
     */
    public const HIGH_INTENT_JOB_RULES = [
        'matching_job',
        'smart_job_alert',
    ];

    /**
     * Engagement tier weekly caps based on recency of `last_active_at`.
     */
    public const TIER_ACTIVE_MAX_PER_WEEK = 5;

    public const TIER_COOLING_MAX_PER_WEEK = 2;

    public const TIER_DORMANT_MAX_PER_WEEK = 1;

    /**
     * Determine the user's engagement tier from `last_active_at`.
     * Active: <= 7d, Cooling: 8–30d, Dormant: > 30d or null.
     */
    public function engagementTier(NotificationPreference $preference, Carbon $now): string
    {
        if ($preference->last_active_at === null) {
            return 'dormant';
        }

        $daysInactive = $preference->last_active_at->diffInDays($now, false);
        if ($daysInactive <= 7) {
            return 'active';
        }
        if ($daysInactive <= 30) {
            return 'cooling';
        }

        return 'dormant';
    }

    /**
     * Compute effective weekly push cap combining:
     * 1. Engagement tier cap (Active 5, Cooling 2, Dormant 1)
     * 2. User's explicit `max_per_week` (if lower)
     * 3. Consecutive-unopened backoff (>= 3 halves min 1; >= 6 caps to 1)
     */
    public function effectiveMaxPerWeek(NotificationPreference $preference, Carbon $now): int
    {
        $tierCap = match ($this->engagementTier($preference, $now)) {
            'active' => self::TIER_ACTIVE_MAX_PER_WEEK,
            'cooling' => self::TIER_COOLING_MAX_PER_WEEK,
            default => self::TIER_DORMANT_MAX_PER_WEEK,
        };

        $userCap = (int) ($preference->max_per_week ?? config('smart_notifications.default_max_per_week', 4));
        if ($userCap <= 0) {
            return 0;
        }

        $cap = min($userCap, $tierCap);

        $unopened = (int) ($preference->consecutive_unopened ?? 0);
        if ($unopened >= 6) {
            $cap = min($cap, 1);
        } elseif ($unopened >= 3) {
            $cap = max(1, (int) floor($cap / 2));
        }

        return $cap;
    }

    /**
     * Whether backoff (>= 10 consecutive unopened) pauses this rule.
     * High-intent job matches remain allowed.
     */
    public function isPausedByBackoff(NotificationPreference $preference, string $ruleKey): bool
    {
        $unopened = (int) ($preference->consecutive_unopened ?? 0);
        if ($unopened < 10) {
            return false;
        }

        return ! in_array($ruleKey, self::HIGH_INTENT_JOB_RULES, true);
    }

    /**
     * @param  Collection<int, NotificationDecision>  $recentDecisions
     * @return array{allowed: bool, reason: ?string, scheduled_for: ?Carbon}
     */
    public function evaluate(
        User $user,
        NotificationPreference $preference,
        DailyNotificationCandidate $candidate,
        Collection $recentDecisions,
        ?Carbon $now = null,
    ): array {
        $now = $now?->copy() ?? now();

        if (! config('smart_notifications.enabled')) {
            return $this->deny('feature_disabled');
        }

        if (! $preference->enabled) {
            return $this->deny('opted_out');
        }

        if ($candidate->ruleKey === 'city_daily_digest' && $preference->city_digest_enabled === false) {
            return $this->deny('city_digest_disabled');
        }

        if (in_array($candidate->ruleKey, self::GENERAL_TIP_RULES, true) && $preference->general_tips_enabled === false) {
            return $this->deny('general_tips_disabled');
        }

        if ($this->isPausedByBackoff($preference, $candidate->ruleKey)) {
            return $this->deny('backoff_paused');
        }

        if ($user->fcmTokens()->where('is_active', true)->doesntExist()) {
            return $this->deny('no_active_token');
        }

        $localNow = $this->localNow($preference, $now);

        if ($this->inQuietHours($preference, $localNow)) {
            return $this->deny('quiet_hours');
        }

        $scheduledFor = $this->nextDeliveryTime($preference, $localNow, $now);
        if ($scheduledFor === null) {
            return $this->deny('outside_delivery_window');
        }

        $recentHours = (int) config('smart_notifications.recent_activity_hours', 3);
        if ($preference->last_active_at !== null
            && $preference->last_active_at->greaterThan($now->copy()->subHours($recentHours))) {
            return $this->deny('recently_active');
        }

        // Unified 1-push/local-day cap across planner + campaign.
        $localDate = $localNow->toDateString();
        if ($this->hasUnifiedSendOnLocalDate($recentDecisions, $preference, $localDate)) {
            return $this->deny('daily_cap');
        }

        $minGapHours = (int) config('smart_notifications.minimum_gap_hours', 24);
        $lastActiveSend = $recentDecisions
            ->filter(function (NotificationDecision $d): bool {
                if (! in_array($d->status, NotificationDecision::ACTIVE_STATUSES, true)) {
                    return false;
                }
                $source = $d->source ?? NotificationDecision::SOURCE_PLANNER;

                return in_array($source, [NotificationDecision::SOURCE_PLANNER, NotificationDecision::SOURCE_CAMPAIGN], true);
            })
            ->sortByDesc(fn (NotificationDecision $d) => $d->queued_at ?? $d->created_at)
            ->first();

        if ($lastActiveSend !== null) {
            $anchor = $lastActiveSend->queued_at ?? $lastActiveSend->created_at;
            if ($anchor !== null && $anchor->greaterThan($now->copy()->subHours($minGapHours))) {
                return $this->deny('min_gap');
            }
        }

        $maxPerWeek = $this->effectiveMaxPerWeek($preference, $now);
        $weekCount = $this->activeCountInLastDays($recentDecisions, $now, 7);

        if ($weekCount >= $maxPerWeek) {
            return $this->deny('weekly_cap');
        }

        $cooldownDays = (int) (config('smart_notifications.rule_cooldowns_days.'.$candidate->ruleKey) ?? 3);
        $sameRuleRecent = $recentDecisions
            ->filter(function (NotificationDecision $d) use ($candidate, $now, $cooldownDays) {
                if ($d->rule_key !== $candidate->ruleKey) {
                    return false;
                }
                if (! in_array($d->status, NotificationDecision::ACTIVE_STATUSES, true)) {
                    return false;
                }
                $anchor = $d->queued_at ?? $d->created_at;

                return $anchor !== null && $anchor->greaterThan($now->copy()->subDays($cooldownDays));
            })
            ->isNotEmpty();

        if ($sameRuleRecent) {
            return $this->deny('rule_cooldown');
        }

        $idempotencyKey = $this->idempotencyKey($user->id, $candidate->ruleKey, $localDate);
        if (NotificationDecision::query()->where('idempotency_key', $idempotencyKey)->exists()) {
            return $this->deny('already_planned_today');
        }

        return [
            'allowed' => true,
            'reason' => null,
            'scheduled_for' => $scheduledFor,
            'idempotency_key' => $idempotencyKey,
            'local_date' => $localDate,
        ];
    }

    /**
     * Policy evaluation for per-user campaign dispatches through the unified ledger.
     *
     * Unless `$urgentBypassQuietHours` is true, enforces quiet hours, 3h recent activity
     * guard, unified 1-push/local-day cap (across planner + campaign), backoff pause,
     * and engagement-tier weekly cap. User opt-out and active token are always enforced.
     *
     * @param  Collection<int, NotificationDecision>  $recentDecisions
     * @return array{allowed: bool, reason: ?string, scheduled_for: ?Carbon}
     */
    public function evaluateCampaign(
        User $user,
        NotificationPreference $preference,
        Collection $recentDecisions,
        bool $urgentBypassQuietHours = false,
        ?Carbon $now = null,
        bool $assumeActiveToken = false,
    ): array {
        $now = $now?->copy() ?? now();

        if (! $preference->enabled) {
            return $this->deny('opted_out');
        }

        if (! $assumeActiveToken && $user->fcmTokens()->where('is_active', true)->doesntExist()) {
            return $this->deny('no_active_token');
        }

        if (! $urgentBypassQuietHours) {
            if ($this->isPausedByBackoff($preference, 'campaign')) {
                return $this->deny('backoff_paused');
            }

            $localNow = $this->localNow($preference, $now);

            if ($this->inQuietHours($preference, $localNow)) {
                return $this->deny('quiet_hours');
            }

            $recentHours = (int) config('smart_notifications.recent_activity_hours', 3);
            if ($preference->last_active_at !== null
                && $preference->last_active_at->greaterThan($now->copy()->subHours($recentHours))) {
                return $this->deny('recently_active');
            }

            $localDate = $localNow->toDateString();
            if ($this->hasUnifiedSendOnLocalDate($recentDecisions, $preference, $localDate)) {
                return $this->deny('daily_cap');
            }

            $maxPerWeek = $this->effectiveMaxPerWeek($preference, $now);
            $weekCount = $this->activeCountInLastDays($recentDecisions, $now, 7);
            if ($weekCount >= $maxPerWeek) {
                return $this->deny('weekly_cap');
            }
        }

        return [
            'allowed' => true,
            'reason' => null,
            'scheduled_for' => $now->copy(),
        ];
    }

    /**
     * Policy evaluation for instant / post-aggregation smart job alerts.
     * Exempt from the unified planner+campaign 1/day cap and backoff >= 10 pause,
     * while enforcing global toggle, opt-in, active token, quiet hours,
     * daily smart-alert cap, minimum gap, and weekly notification cap.
     *
     * @param  Collection<int, NotificationDecision>  $recentDecisions
     * @return array{allowed: bool, reason: ?string, scheduled_for: ?Carbon}
     */
    public function evaluateSmartJobAlert(
        User $user,
        NotificationPreference $preference,
        Collection $recentDecisions,
        ?Carbon $now = null,
        bool $assumeActiveToken = false,
    ): array {
        $now = $now?->copy() ?? now();

        if (! config('smart_notifications.enabled')) {
            return $this->deny('feature_disabled');
        }

        if (! $preference->enabled) {
            return $this->deny('opted_out');
        }

        if (! $assumeActiveToken && $user->fcmTokens()->where('is_active', true)->doesntExist()) {
            return $this->deny('no_active_token');
        }

        $localNow = $this->localNow($preference, $now);

        if ($this->inQuietHours($preference, $localNow)) {
            return $this->deny('quiet_hours');
        }

        $activeRecent = $recentDecisions
            ->filter(fn (NotificationDecision $d) => in_array($d->status, NotificationDecision::ACTIVE_STATUSES, true));

        $smartRecent = $activeRecent
            ->filter(fn (NotificationDecision $d) => ($d->source ?? NotificationDecision::SOURCE_PLANNER) === NotificationDecision::SOURCE_SMART_JOB_ALERT);

        $maxPerDay = max(1, (int) config('smart_notifications.smart_job_alert_max_per_day', 1));
        $dayStartUtc = $now->copy()->subHours(24);
        $dayCount = $smartRecent
            ->filter(function (NotificationDecision $d) use ($dayStartUtc) {
                $anchor = $d->queued_at ?? $d->created_at;

                return $anchor !== null && $anchor->greaterThanOrEqualTo($dayStartUtc);
            })
            ->count();

        if ($dayCount >= $maxPerDay) {
            return $this->deny('daily_cap');
        }

        $minGapHours = (int) config('smart_notifications.minimum_gap_hours', 24);
        $lastActiveSend = $smartRecent
            ->sortByDesc(fn (NotificationDecision $d) => $d->queued_at ?? $d->created_at)
            ->first();

        if ($lastActiveSend !== null) {
            $anchor = $lastActiveSend->queued_at ?? $lastActiveSend->created_at;
            if ($anchor !== null && $anchor->greaterThan($now->copy()->subHours($minGapHours))) {
                return $this->deny('min_gap');
            }
        }

        $maxPerWeek = $this->effectiveMaxPerWeek($preference, $now);
        $weekCount = $activeRecent
            ->filter(function (NotificationDecision $d) use ($now) {
                $anchor = $d->queued_at ?? $d->created_at;

                return $anchor !== null && $anchor->greaterThanOrEqualTo($now->copy()->subDays(7));
            })
            ->count();

        if ($weekCount >= $maxPerWeek) {
            return $this->deny('weekly_cap');
        }

        return [
            'allowed' => true,
            'reason' => null,
            'scheduled_for' => $now->copy(),
        ];
    }

    public function idempotencyKey(int $userId, string $ruleKey, string $localDate): string
    {
        return "daily:{$userId}:{$ruleKey}:{$localDate}";
    }

    public function localNow(NotificationPreference $preference, ?Carbon $now = null): Carbon
    {
        $now = $now?->copy() ?? now();
        $offset = (int) $preference->timezone_offset_minutes;

        return $now->copy()->utcOffset($offset);
    }

    public function inQuietHours(NotificationPreference $preference, Carbon $localNow): bool
    {
        $start = $this->minutesOfDay((string) $preference->quiet_hours_start);
        $end = $this->minutesOfDay((string) $preference->quiet_hours_end);
        $current = ($localNow->hour * 60) + $localNow->minute;

        if ($start === $end) {
            return false;
        }

        // Quiet window may wrap midnight (e.g. 21:00–09:00).
        if ($start < $end) {
            return $current >= $start && $current < $end;
        }

        return $current >= $start || $current < $end;
    }

    /**
     * Return a UTC delivery time if we are inside the preferred local window.
     */
    public function nextDeliveryTime(
        NotificationPreference $preference,
        Carbon $localNow,
        Carbon $utcNow,
    ): ?Carbon {
        $preferred = $this->minutesOfDay((string) $preference->preferred_time);
        $window = (int) config('smart_notifications.delivery_window_minutes', 30);
        $current = ($localNow->hour * 60) + $localNow->minute;

        $diff = abs($current - $preferred);
        // Also handle wrap-around near midnight.
        $diff = min($diff, 1440 - $diff);

        if ($diff > $window) {
            return null;
        }

        return $utcNow->copy();
    }

    /**
     * Check if any active planner or campaign decision was already sent on `$localDate`.
     *
     * @param  Collection<int, NotificationDecision>  $recentDecisions
     */
    private function hasUnifiedSendOnLocalDate(
        Collection $recentDecisions,
        NotificationPreference $preference,
        string $localDate,
    ): bool {
        $offset = (int) $preference->timezone_offset_minutes;

        return $recentDecisions
            ->filter(function (NotificationDecision $d) use ($offset, $localDate): bool {
                if (! in_array($d->status, NotificationDecision::ACTIVE_STATUSES, true)) {
                    return false;
                }
                $source = $d->source ?? NotificationDecision::SOURCE_PLANNER;
                if (! in_array($source, [NotificationDecision::SOURCE_PLANNER, NotificationDecision::SOURCE_CAMPAIGN], true)) {
                    return false;
                }
                $anchor = $d->queued_at ?? $d->created_at;
                if ($anchor === null) {
                    return false;
                }

                return $anchor->copy()->utcOffset($offset)->toDateString() === $localDate;
            })
            ->isNotEmpty();
    }

    /**
     * @param  Collection<int, NotificationDecision>  $recentDecisions
     */
    private function activeCountInLastDays(Collection $recentDecisions, Carbon $now, int $days): int
    {
        return $recentDecisions
            ->filter(function (NotificationDecision $d) use ($now, $days): bool {
                if (! in_array($d->status, NotificationDecision::ACTIVE_STATUSES, true)) {
                    return false;
                }
                $anchor = $d->queued_at ?? $d->created_at;

                return $anchor !== null && $anchor->greaterThanOrEqualTo($now->copy()->subDays($days));
            })
            ->count();
    }

    private function minutesOfDay(string $hhmm): int
    {
        // Accept HH:MM and HH:MM:SS (DB time columns often include seconds).
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?$/', trim($hhmm), $m)) {
            return 18 * 60 + 30;
        }

        $h = max(0, min(23, (int) $m[1]));
        $min = max(0, min(59, (int) $m[2]));

        return ($h * 60) + $min;
    }

    /**
     * @return array{allowed: bool, reason: string, scheduled_for: null}
     */
    private function deny(string $reason): array
    {
        return [
            'allowed' => false,
            'reason' => $reason,
            'scheduled_for' => null,
        ];
    }
}
