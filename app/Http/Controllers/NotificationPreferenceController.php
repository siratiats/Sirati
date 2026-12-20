<?php

namespace App\Http\Controllers;

use App\Services\I18n\ServerText;
use App\Services\Notifications\CityInferenceService;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class NotificationPreferenceController extends Controller
{
    public function __construct(
        private readonly NotificationPreferenceService $preferences,
        private readonly CityInferenceService $cityInference,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $preference = $this->preferences->forUser($request->user());

        return response()->json([
            'data' => $this->preferences->toArray($preference),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'language' => ['sometimes', 'string', Rule::in(['ar', 'en'])],
            'timezone_offset_minutes' => ['sometimes', 'integer', 'between:-720,840'],
            'preferred_time' => ['sometimes', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'quiet_hours_start' => ['sometimes', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'quiet_hours_end' => ['sometimes', 'string', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d$/'],
            'max_per_week' => ['sometimes', 'integer', 'min:0', 'max:14'],
            'preferred_city' => ['sometimes', 'nullable', 'string', 'max:64'],
            'city_digest_enabled' => ['sometimes', 'boolean'],
            'general_tips_enabled' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('preferred_city', $validated)) {
            $rawCity = $validated['preferred_city'];
            if ($rawCity === null || trim((string) $rawCity) === '') {
                $validated['preferred_city'] = null;
            } else {
                $resolved = $this->cityInference->resolveRaw((string) $rawCity);
                if ($resolved === null) {
                    throw ValidationException::withMessages([
                        'preferred_city' => ['The selected city is invalid.'],
                    ]);
                }
                $validated['preferred_city'] = $resolved;
            }
        }

        $user = $request->user();
        $wasEnabled = $this->preferences->forUser($user)->enabled;
        $preference = $this->preferences->update($user, $validated);

        if (array_key_exists('preferred_city', $validated) && filled($validated['preferred_city']) && ! filled($user->city_code)) {
            $user->forceFill(['city_code' => $validated['preferred_city']])->save();
        }

        // Keep device token active state aligned when toggling push via preferences.
        if (array_key_exists('enabled', $validated)) {
            if ($request->boolean('enabled')) {
                if (! $wasEnabled || $user->fcmTokens()->where('is_active', true)->doesntExist()) {
                    // Reactivate only the newest inactive token per device: older rotated tokens
                    // (T1 superseded by T2) must stay inactive or the device is pushed twice.
                    $activeDevices = $user->fcmTokens()
                        ->where('is_active', true)
                        ->pluck('device_id')
                        ->filter(fn ($deviceId) => filled($deviceId))
                        ->map(fn ($deviceId) => (string) $deviceId)
                        ->all();

                    $newestPerDevice = [];
                    $user->fcmTokens()
                        ->where('is_active', false)
                        ->whereNotNull('last_seen_at')
                        ->orderByDesc('last_seen_at')
                        ->orderByDesc('id')
                        ->get(['id', 'device_id'])
                        ->each(function ($token) use (&$newestPerDevice, $activeDevices): void {
                            // Tokens without a device_id cannot be grouped: each is its own device.
                            $deviceKey = filled($token->device_id) ? 'device:'.$token->device_id : 'token:'.$token->id;
                            if (in_array((string) $token->device_id, $activeDevices, true) || isset($newestPerDevice[$deviceKey])) {
                                return;
                            }
                            $newestPerDevice[$deviceKey] = $token->id;
                        });

                    if ($newestPerDevice !== []) {
                        $user->fcmTokens()
                            ->whereIn('id', array_values($newestPerDevice))
                            ->update(['is_active' => true]);
                    }
                }
            } else {
                $user->fcmTokens()->where('is_active', true)->update(['is_active' => false]);
            }
        }

        return response()->json([
            'message' => ServerText::t('serverNotificationsPreferencesUpdated'),
            'data' => $this->preferences->toArray($preference),
        ]);
    }
}
