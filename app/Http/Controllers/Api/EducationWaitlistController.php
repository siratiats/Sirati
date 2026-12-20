<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EducationWaitlistEntry;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EducationWaitlistController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->hasVerifiedEmail(), 403, 'Email address is not verified.');
        $email = strtolower(trim((string) $user->email));

        $entry = $this->findExistingForUser($user->id, $email);

        return response()->json([
            'registered' => $entry !== null,
            'registered_at' => $entry?->created_at?->toISOString(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user !== null && $user->hasVerifiedEmail(), 403, 'Email address is not verified.');

        $validated = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(['ios', 'android', 'web'])],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $email = strtolower(trim((string) $user->email));

        $existing = $this->findExistingForUser($user->id, $email);

        if ($existing !== null) {
            if ($existing->user_id === null) {
                $existing->update(['user_id' => $user->id]);
            }

            return response()->json([
                'registered' => true,
                'already_registered' => true,
                'registered_at' => $existing->created_at?->toISOString(),
            ], 200);
        }

        $platform = $validated['platform'] ?? null;
        if ($platform === null) {
            $platform = $user->fcmTokens()
                ->whereIn('platform', ['ios', 'android'])
                ->latest('last_seen_at')
                ->value('platform');
        }
        $normalizedPlatform = EducationWaitlistEntry::normalizePlatform($platform);

        try {
            $entry = EducationWaitlistEntry::create([
                'user_id' => $user->id,
                'name' => Str::limit(trim((string) $user->name), 160, ''),
                'phone' => $user->phone ? Str::limit(trim((string) $user->phone), 40, '') : null,
                'email' => Str::limit($email, 190, ''),
                'region' => $user->location ? Str::limit(trim((string) $user->location), 120, '') : null,
                'platform' => $normalizedPlatform,
                'app_version' => isset($validated['app_version']) ? Str::limit(trim((string) $validated['app_version']), 40, '') : null,
            ]);
        } catch (QueryException $exception) {
            // Only treat as idempotent success if a concurrent request actually inserted the row.
            $existing = $this->findExistingForUser($user->id, $email);

            if ($existing === null) {
                throw $exception;
            }

            return response()->json([
                'registered' => true,
                'already_registered' => true,
                'registered_at' => $existing->created_at?->toISOString(),
            ], 200);
        }

        return response()->json([
            'registered' => true,
            'already_registered' => false,
            'registered_at' => $entry->created_at?->toISOString(),
        ], 201);
    }

    private function findExistingForUser(int $userId, string $email): ?EducationWaitlistEntry
    {
        return EducationWaitlistEntry::query()
            ->where('user_id', $userId)
            ->first()
            ?? EducationWaitlistEntry::query()
                ->whereNull('user_id')
                ->where('email', $email)
                ->first();
    }
}
