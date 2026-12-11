<?php

namespace App\Http\Controllers;

use App\Models\UserFcmToken;
use App\Services\I18n\ServerText;
use App\Services\Notifications\NotificationPreferenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class FcmTokenController extends Controller
{
    public function store(
        Request $request,
        NotificationPreferenceService $preferences,
    ): JsonResponse {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:'.UserFcmToken::MAX_TOKEN_LENGTH],
            'device_id' => ['nullable', 'string', 'max:255'],
            'platform' => ['nullable', 'string', Rule::in(['android', 'ios'])],
            'app_version' => ['nullable', 'string', 'max:50'],
            'language' => ['nullable', 'string', Rule::in(['ar', 'en'])],
            'timezone_offset_minutes' => ['nullable', 'integer', 'between:-720,840'],
            'notifications_enabled' => ['nullable', 'boolean'],
            'explicit_opt_in' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $token = $validated['token'];
        $tokenHash = UserFcmToken::hashToken($token);
        $deviceId = $validated['device_id'] ?? null;

        $currentPreference = $preferences->forUser($user);
        $explicitOptIn = (bool) ($validated['explicit_opt_in'] ?? false);
        $requestedEnabled = array_key_exists('notifications_enabled', $validated)
            && $validated['notifications_enabled'] !== null
            ? (bool) $validated['notifications_enabled']
            : null;

        // Preserve a server-side opt-out across automatic app-start token syncs
        // (e.g. reinstall / re-login) unless the user explicitly re-enabled push.
        $effectiveEnabled = match (true) {
            $requestedEnabled === false => false,
            $explicitOptIn => true,
            ! $currentPreference->enabled => false,
            default => $requestedEnabled ?? true,
        };

        // Only per-install UUIDs identify one device; older app builds sent the
        // Android build id, which many phones share.
        if ($deviceId !== null && Str::isUuid($deviceId)) {
            UserFcmToken::where('device_id', $deviceId)
                ->where('token_hash', '!=', $tokenHash)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'last_seen_at' => now(),
                ]);
        }

        UserFcmToken::where('token_hash', $tokenHash)
            ->where('user_id', '!=', $user->id)
            ->update([
                'is_active' => false,
                'last_seen_at' => now(),
            ]);

        $fcmToken = UserFcmToken::updateOrCreate(
            ['token_hash' => $tokenHash],
            [
                'token' => $token,
                'user_id' => $user->id,
                'device_id' => $validated['device_id'] ?? null,
                'platform' => $validated['platform'] ?? null,
                'app_version' => $validated['app_version'] ?? null,
                'is_active' => $effectiveEnabled,
                'last_seen_at' => now(),
            ],
        );

        // Keep server-side preference aligned with the device so automation
        // respects opt-out even after reinstall/re-login token re-register.
        $prefUpdates = ['last_active_at' => now()];
        if (array_key_exists('language', $validated) && $validated['language'] !== null) {
            $prefUpdates['language'] = $validated['language'];
        }
        if (array_key_exists('timezone_offset_minutes', $validated)
            && $validated['timezone_offset_minutes'] !== null) {
            $prefUpdates['timezone_offset_minutes'] = $validated['timezone_offset_minutes'];
        }
        if ($requestedEnabled === false || $explicitOptIn) {
            $prefUpdates['enabled'] = $effectiveEnabled;
        }
        $preferences->update($user, $prefUpdates);

        return response()->json([
            'message' => ServerText::t('serverNotificationsTokenRegistered'),
            'data' => [
                'id' => $fcmToken->id,
                'device_id' => $fcmToken->device_id,
                'platform' => $fcmToken->platform,
                'is_active' => $fcmToken->is_active,
                'last_seen_at' => $fcmToken->last_seen_at?->toISOString(),
            ],
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:'.UserFcmToken::MAX_TOKEN_LENGTH],
            // When true, also persists server-side opt-out (Settings toggle).
            // Logout/token-refresh deactivation must NOT permanently opt the user out.
            'opt_out' => ['sometimes', 'boolean'],
        ]);

        UserFcmToken::where('user_id', $request->user()->id)
            ->where('token_hash', UserFcmToken::hashToken($validated['token']))
            ->delete();

        if ($request->boolean('opt_out')) {
            app(NotificationPreferenceService::class)
                ->update($request->user(), ['enabled' => false]);
        }

        return response()->json([
            'message' => ServerText::t('serverNotificationsTokenRemoved'),
        ]);
    }
}
