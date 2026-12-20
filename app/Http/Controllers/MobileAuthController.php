<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsMobileAuthPayload;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Models\City;
use App\Models\JobTitle;
use App\Models\User;
use App\Services\CvTemplateRenderer;
use App\Services\EmailVerificationService;
use App\Services\I18n\ServerText;
use App\Services\PasswordResetService;
use App\Services\SocialAuth\AppleTokenService;
use App\Services\SocialAuth\SocialAccountLinker;
use App\Services\SocialAuth\SocialAuthProviders;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    use BuildsMobileAuthPayload;

    public function __construct(
        private readonly EmailVerificationService $emailVerification,
        private readonly PasswordResetService $passwordReset,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $validated = $request->validated();

        [$jobTitleId, $jobTitleOther] = $this->normalizedJobTitleFields($validated);
        [$cityCode, $location] = $this->normalizedLocationFields($validated);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'city_code' => $cityCode,
            'location' => $location,
            'job_title_id' => $jobTitleId,
            'job_title_other' => $jobTitleOther,
            'password' => $validated['password'],
        ]);

        // New accounts must verify email before using protected features.
        // Queue-dispatch failures must not roll back account creation. SMTP
        // transport failures are retried by the queued notification instead.
        try {
            $this->emailVerification->send($user, force: true);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json($this->tokenPayload($user->loadMissing(['jobTitle', 'city']), $validated['device_name'] ?? null), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $normalizedEmail = mb_strtolower(trim((string) $validated['email']), 'UTF-8');
        $user = User::query()->whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ServerText::t('serverAuthInvalidCredentials'),
            ]);
        }

        // Unverified users still get a token so the app can complete verification.
        // Protected APIs remain blocked until email_verified_at is set.
        if (! $user->hasVerifiedEmail()) {
            try {
                $this->emailVerification->send($user);
            } catch (ValidationException) {
                // Resend throttled — user can still verify with the previous code.
            }
        }

        return response()->json($this->tokenPayload($user->loadMissing(['jobTitle', 'city']), $validated['device_name'] ?? null));
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:6'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $this->emailVerification->verify($user, $validated['code']);

        return response()->json([
            'message' => ServerText::t('serverAuthEmailVerified'),
            'data' => $this->userPayload($user->fresh()->loadMissing(['jobTitle', 'city'])),
        ]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'message' => ServerText::t('serverAuthEmailAlreadyVerified'),
                'data' => $this->userPayload($user->loadMissing(['jobTitle', 'city'])),
            ]);
        }

        $this->emailVerification->send($user);

        return response()->json([
            'message' => ServerText::t('serverAuthVerificationCodeSent'),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $normalizedEmail = mb_strtolower(trim((string) $validated['email']), 'UTF-8');
        $cooldownKey = 'password_reset_email_throttle:'.hash('sha256', $normalizedEmail);

        // Apply the same resend cooldown atomically regardless of whether the
        // account exists so repeat requests never act as an enumeration oracle.
        if (! \Illuminate\Support\Facades\Cache::add($cooldownKey, true, now()->addSeconds(60))) {
            throw ValidationException::withMessages([
                'email' => ServerText::t('serverAuthResetResendWait'),
            ]);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();

        // Same response whether the email exists — avoid account enumeration.
        if ($user) {
            try {
                $this->passwordReset->send($user, force: true);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'message' => ServerText::t('serverAuthResetCodeSent'),
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'size:6'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $normalizedEmail = mb_strtolower(trim((string) $validated['email']), 'UTF-8');
        $user = User::query()->whereRaw('LOWER(email) = ?', [$normalizedEmail])->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'code' => ServerText::t('serverAuthInvalidCode'),
            ]);
        }

        $this->passwordReset->reset(
            $user,
            $validated['code'],
            $validated['password'],
        );

        return response()->json([
            'message' => ServerText::t('serverAuthPasswordReset'),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->userPayload($request->user()->loadMissing(['jobTitle', 'city'])),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'message' => ServerText::t('serverAuthLoggedOut'),
        ]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ServerText::t('serverAuthCurrentPasswordWrong'),
            ]);
        }

        $user->password = $validated['password'];
        $user->save();

        $currentId = $user->currentAccessToken()?->id;
        $user->tokens()
            ->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))
            ->delete();

        return response()->json([
            'message' => ServerText::t('serverAuthPasswordChanged'),
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        $validated = $request->validated();

        /** @var User $user */
        $user = $request->user();
        $user->name = $validated['name'];

        // Email and phone stay read-only here; location/city_code only change
        // when the client sends at least one of them.
        if (array_key_exists('city_code', $validated) || array_key_exists('location', $validated)) {
            [$cityCode, $location] = $this->normalizedLocationFields($validated);
            $user->city_code = $cityCode;
            $user->location = $location;
        }

        // Only touch job title fields when the client sends them — older app
        // builds only patch the name and must not wipe existing targeting data.
        if (array_key_exists('job_title_id', $validated) || array_key_exists('job_title_other', $validated)) {
            [$jobTitleId, $jobTitleOther] = $this->normalizedJobTitleFields($validated, $user->job_title_id);
            $user->job_title_id = $jobTitleId;
            $user->job_title_other = $jobTitleOther;
        }

        $user->save();

        return response()->json([
            'data' => $this->userPayload($user->fresh()->loadMissing(['jobTitle', 'city'])),
        ]);
    }

    /**
     * Profile photo, shown in the app. The app crops it square before upload;
     * when GD + WebP are available, oversized or lossless PNG uploads are
     * resized (<= 512px) and re-encoded as compact WebP (~20-40 KB instead of
     * ~600 KB PNG) for instant mobile/CDN delivery.
     */
    public function uploadAvatar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:5120', 'dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $previous = $user->avatar_path;

        /** @var UploadedFile $file */
        $file = $validated['avatar'];
        $path = $this->storeOptimizedAvatar($file);
        if ($path === false) {
            abort(500, ServerText::t('serverAuthAvatarSaveFailed'));
        }

        $user->forceFill(['avatar_path' => $path])->save();
        if ($previous !== null && $previous !== $path) {
            Storage::disk('public')->delete($previous);
        }

        return response()->json([
            'data' => $this->userPayload($user->fresh()->loadMissing(['jobTitle', 'city'])),
        ]);
    }

    private function storeOptimizedAvatar(UploadedFile $file): string|false
    {
        $realPath = $file->getRealPath();
        if (
            $realPath !== false
            && extension_loaded('gd')
            && function_exists('imagewebp')
            && function_exists('imagecreatefromstring')
        ) {
            $raw = @file_get_contents($realPath);
            $src = is_string($raw) && $raw !== '' ? @imagecreatefromstring($raw) : false;
            if ($src instanceof \GdImage) {
                $width = imagesx($src);
                $height = imagesy($src);
                $maxSide = 512;
                $targetW = $width;
                $targetH = $height;

                if ($width > $maxSide || $height > $maxSide) {
                    if ($width >= $height) {
                        $targetW = $maxSide;
                        $targetH = max(1, (int) round($height * ($maxSide / $width)));
                    } else {
                        $targetH = $maxSide;
                        $targetW = max(1, (int) round($width * ($maxSide / $height)));
                    }
                }

                $dest = imagecreatetruecolor($targetW, $targetH);
                if ($dest instanceof \GdImage) {
                    imagealphablending($dest, false);
                    imagesavealpha($dest, true);
                    $transparent = imagecolorallocatealpha($dest, 0, 0, 0, 127);
                    imagefilledrectangle($dest, 0, 0, $targetW, $targetH, $transparent);
                    imagecopyresampled($dest, $src, 0, 0, 0, 0, $targetW, $targetH, $width, $height);

                    ob_start();
                    $encoded = imagewebp($dest, null, 85);
                    $webpBytes = ob_get_clean();
                    unset($dest, $src);

                    if ($encoded && is_string($webpBytes) && $webpBytes !== '') {
                        $path = 'avatars/'.Str::uuid()->toString().'.webp';
                        if (Storage::disk('public')->put($path, $webpBytes)) {
                            return $path;
                        }
                    }
                } else {
                    unset($src);
                }
            }
        }

        return $file->storeAs(
            'avatars',
            Str::uuid()->toString().'.'.$file->extension(),
            'public',
        );
    }

    public function deleteAvatar(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->avatar_path !== null) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return response()->json([
            'data' => $this->userPayload($user->fresh()->loadMissing(['jobTitle', 'city'])),
        ]);
    }

    public function deleteAccount(Request $request, SocialAuthProviders $providers, SocialAccountLinker $linker): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasPassword()) {
            $validated = $request->validate([
                'password' => ['required', 'string'],
            ]);

            if (! Hash::check($validated['password'], $user->password)) {
                throw ValidationException::withMessages([
                    'password' => ServerText::t('serverAuthPasswordWrong'),
                ]);
            }
        } else {
            // Google/Apple-only accounts confirm by signing in with the provider again.
            $validated = $request->validate([
                'provider' => ['required', 'string', Rule::in(SocialAuthProviders::names())],
                'id_token' => ['required', 'string', 'max:8192'],
                'nonce' => ['nullable', 'string', 'max:255'],
            ]);

            try {
                $identity = $providers->verifier($validated['provider'])
                    ->verify($validated['id_token'], ['nonce' => $validated['nonce'] ?? null]);
            } catch (\App\Services\SocialAuth\SocialAuthException $e) {
                if ($e->reason === \App\Services\SocialAuth\SocialAuthException::INVALID_TOKEN) {
                    throw ValidationException::withMessages([
                        'id_token' => $e->userMessage(),
                    ]);
                }

                throw $e;
            }

            if ($linker->linkedUser($identity)?->is($user) !== true) {
                throw ValidationException::withMessages([
                    'id_token' => ServerText::t('serverAuthSocialAccountMismatch'),
                ]);
            }
        }

        // Hard-delete owned content first. CV tables use nullOnDelete FKs, so
        // without this step rows would remain with user_id = null (privacy risk).
        $user->cvAnalyses()->delete();
        app(\App\Services\Vault\VaultStorageService::class)->purgeUserVault($user);
        $pdfRenderer = app(CvTemplateRenderer::class);
        $cvIds = $user->generatedCvs()->pluck('id');
        foreach ($cvIds as $cvId) {
            $pdfRenderer->deletePdfArtifacts($cvId);
        }
        $user->generatedCvs()->delete();
        // Close the interval in which an already-running renderer could publish
        // between the pre-delete cleanup and the mass delete (no model events).
        foreach ($cvIds as $cvId) {
            $pdfRenderer->deletePdfArtifacts($cvId);
        }
        if ($user->avatar_path !== null) {
            Storage::disk('public')->delete($user->avatar_path);
        }
        $user->mobileNotifications()->delete();
        if (\Illuminate\Support\Facades\Schema::hasTable('education_waitlist_entries')) {
            \App\Models\EducationWaitlistEntry::where('user_id', $user->id)->delete();
        }
        $user->fcmTokens()->delete();
        $user->tokens()->delete();
        // App Store 5.1.1(v): deleting the account revokes Sign in with Apple.
        $apple = app(AppleTokenService::class);
        foreach ($user->socialAccounts()->where('provider', 'apple')->whereNotNull('refresh_token')->get() as $account) {
            $apple->revoke($account->refresh_token, (string) $account->client_id);
        }
        $user->delete();

        return response()->json([
            'message' => ServerText::t('serverAuthAccountDeleted'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: int|null, 1: string|null}
     */
    private function normalizedJobTitleFields(array $validated, ?int $existingJobTitleId = null): array
    {
        $jobTitleId = array_key_exists('job_title_id', $validated)
            ? ($validated['job_title_id'] !== null ? (int) $validated['job_title_id'] : null)
            : $existingJobTitleId;
        $jobTitleOther = isset($validated['job_title_other'])
            ? trim((string) $validated['job_title_other'])
            : null;

        if ($jobTitleOther === '') {
            $jobTitleOther = null;
        }

        if ($jobTitleId === null) {
            return [null, null];
        }

        $title = JobTitle::query()->find($jobTitleId);
        if (! $title || ! $title->isOther()) {
            $jobTitleOther = null;
        }

        return [$jobTitleId, $jobTitleOther];
    }

    /**
     * Resolves canonical city_code and human-readable location while keeping
     * full backward compatibility with older app builds that send only location.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: string|null, 1: string|null}
     */
    private function normalizedLocationFields(array $validated): array
    {
        $hasCityCode = array_key_exists('city_code', $validated);
        $hasLocation = array_key_exists('location', $validated);

        if ($hasCityCode) {
            $cityCode = is_string($validated['city_code']) ? trim($validated['city_code']) : '';
            $rawLocation = $hasLocation ? trim((string) $validated['location']) : '';

            if ($cityCode === '') {
                if ($rawLocation === '') {
                    return [null, null];
                }
                $resolved = City::resolveFromFreeText($rawLocation);

                return [$resolved?->code, $rawLocation];
            }

            $city = City::query()->where('code', $cityCode)->first();
            if ($city !== null && $city->isOther()) {
                return ['other', $rawLocation !== '' ? $rawLocation : null];
            }

            // Canonical Saudi cities persist a single consistent Arabic label
            // regardless of the client's current UI locale so analytics/CV prefill stay uniform.
            return [$cityCode, $city?->name_ar ?? ($rawLocation !== '' ? $rawLocation : null)];
        }

        if ($hasLocation) {
            $rawLocation = trim((string) $validated['location']);
            if ($rawLocation === '') {
                return [null, null];
            }
            $resolved = City::resolveFromFreeText($rawLocation);

            return [$resolved?->code, $rawLocation];
        }

        return [null, null];
    }
}
