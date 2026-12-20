<?php

namespace App\Services\Notifications;

use App\Models\NotificationPreference;
use App\Models\User;

class NotificationPreferenceService
{
    public function forUser(User $user): NotificationPreference
    {
        return NotificationPreference::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'enabled' => true,
                'language' => config('smart_notifications.default_language', 'ar'),
                'timezone_offset_minutes' => (int) config('smart_notifications.default_timezone_offset_minutes', 180),
                'preferred_time' => config('smart_notifications.default_preferred_time', '18:30'),
                'quiet_hours_start' => config('smart_notifications.default_quiet_hours_start', '21:00'),
                'quiet_hours_end' => config('smart_notifications.default_quiet_hours_end', '09:00'),
                'max_per_week' => (int) config('smart_notifications.default_max_per_week', 4),
                'preferred_city' => filled($user->city_code) && $user->city_code !== 'other' ? $user->city_code : null,
                'city_digest_enabled' => true,
                'general_tips_enabled' => true,
                'consecutive_unopened' => 0,
                'backoff_level' => 0,
                'last_active_at' => $user->updated_at ?? $user->created_at ?? now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $user, array $attributes): NotificationPreference
    {
        $preference = $this->forUser($user);
        // Allow last_active_at even though clients rarely set it directly.
        $preference->fill($attributes);
        if (array_key_exists('last_active_at', $attributes)) {
            $preference->last_active_at = $attributes['last_active_at'];
        }
        $preference->save();

        return $preference->refresh();
    }

    public function touchActivity(User $user): NotificationPreference
    {
        $preference = $this->forUser($user);
        $preference->forceFill(['last_active_at' => now()])->save();

        return $preference->refresh();
    }

    /**
     * Increment consecutive_unopened after a push notification is accepted/sent
     * and recompute backoff_level.
     */
    public function recordPushSent(User $user): NotificationPreference
    {
        $preference = $this->forUser($user);
        $nextUnopened = (int) $preference->consecutive_unopened + 1;
        $preference->forceFill([
            'consecutive_unopened' => $nextUnopened,
            'backoff_level' => self::backoffLevelFor($nextUnopened),
        ])->save();

        return $preference->refresh();
    }

    /**
     * Reset consecutive_unopened and backoff_level when the user opens a notification.
     */
    public function recordNotificationOpened(User $user): NotificationPreference
    {
        $preference = $this->forUser($user);
        $preference->forceFill([
            'consecutive_unopened' => 0,
            'backoff_level' => 0,
            'last_active_at' => now(),
        ])->save();

        return $preference->refresh();
    }

    public static function backoffLevelFor(int $consecutiveUnopened): int
    {
        if ($consecutiveUnopened >= 10) {
            return 3;
        }
        if ($consecutiveUnopened >= 6) {
            return 2;
        }
        if ($consecutiveUnopened >= 3) {
            return 1;
        }

        return 0;
    }

    public function toArray(NotificationPreference $preference): array
    {
        return [
            'enabled' => (bool) $preference->enabled,
            'language' => $preference->language,
            'timezone_offset_minutes' => (int) $preference->timezone_offset_minutes,
            'preferred_time' => $preference->preferred_time,
            'quiet_hours_start' => $preference->quiet_hours_start,
            'quiet_hours_end' => $preference->quiet_hours_end,
            'max_per_week' => (int) $preference->max_per_week,
            'preferred_city' => $preference->preferred_city,
            'city_digest_enabled' => $preference->city_digest_enabled === null ? true : (bool) $preference->city_digest_enabled,
            'general_tips_enabled' => $preference->general_tips_enabled === null ? true : (bool) $preference->general_tips_enabled,
            'consecutive_unopened' => (int) ($preference->consecutive_unopened ?? 0),
            'backoff_level' => (int) ($preference->backoff_level ?? 0),
            'last_active_at' => $preference->last_active_at?->toISOString(),
        ];
    }
}
