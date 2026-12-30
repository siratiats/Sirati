<?php

namespace App\Services\Subscriptions;

use App\Exceptions\SubscriptionRequiredException;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\I18n\ServerText;
use App\Support\Conf;
use App\Support\FailClosed;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Single source of truth for "is this allowed on the free plan?".
 *
 * Every paywall decision in the app routes through here so the rules can be
 * read, tested and changed in one place instead of drifting across controllers.
 */
class SubscriptionGate
{
    /**
     * Master switch for existing features. Job Match always requires premium.
     *
     * Only an explicit MONETIZATION_ENABLED decides. Unset, empty or malformed
     * is off in local/testing and a 503 everywhere else, never free access.
     */
    public function isEnforced(): bool
    {
        $enabled = $this->enforcementSetting();
        if ($enabled !== null) {
            return $enabled;
        }

        if (FailClosed::allowsMissingConfiguration()) {
            return false;
        }

        FailClosed::unavailable('Monetization', 'monetization.enabled');
    }

    /** The explicit boolean switch, or null when unset, empty or malformed. */
    private function enforcementSetting(): ?bool
    {
        $enabled = config('monetization.enabled');
        if (is_bool($enabled)) {
            return $enabled;
        }

        if (! is_int($enabled) && (! is_string($enabled) || trim($enabled) === '')) {
            return null;
        }

        return filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /**
     * Enforcement for snapshots that must not break account access: a broken
     * switch reads as enforced, and the gated action itself returns the 503.
     */
    private function enforcedForSnapshot(): bool
    {
        return $this->enforcementSetting() ?? ! FailClosed::allowsMissingConfiguration();
    }

    public function isSubscribed(?User $user): bool
    {
        return $user !== null && $user->isPremium();
    }

    /**
     * A paid account, or any account while enforcement is off.
     */
    public function hasFullAccess(?User $user): bool
    {
        return ! $this->isEnforced() || $this->isSubscribed($user);
    }

    public function allowsDownload(?User $user): bool
    {
        return $this->hasFullAccess($user) || $this->freeAllowsDownload();
    }

    public function allowsEnhancements(?User $user): bool
    {
        return $this->hasFullAccess($user) || $this->freeAllowsEnhancements();
    }

    /**
     * Document Vault ("ملفاتي / مخزن الملفات"): Pro-only for creating folders,
     * uploading/scanning new files, renaming, and downloading stored files.
     * Fails closed when monetization config is missing/malformed.
     */
    public function allowsVault(?User $user): bool
    {
        return $this->hasFullAccess($user);
    }

    public function assertCanUseVault(?User $user): void
    {
        if (! $this->allowsVault($user)) {
            throw new SubscriptionRequiredException(
                feature: 'vault',
                messageKey: 'serverPaywallDownload',
            );
        }
    }

    private function freeAllowsDownload(): bool
    {
        return (bool) config('monetization.free.download', false);
    }

    private function freeAllowsEnhancements(): bool
    {
        return (bool) config('monetization.free.enhancements', false);
    }

    public function allowsFullAnalysis(?User $user): bool
    {
        return $this->hasFullAccess($user);
    }

    /**
     * Free previews carry a watermark so the value is visible but the artefact
     * is not employer-ready.
     */
    public function shouldWatermark(?User $user): bool
    {
        return ! $this->allowsDownload($user);
    }

    // ---------------------------------------------------------------- quotas

    public function dailyCvLimit(): ?int
    {
        return Conf::quota(
            'monetization.free.daily_cv_generations',
            'Daily CV quota',
            'FREE_DAILY_CV_GENERATIONS',
        );
    }

    public function dailyCvEditLimit(): ?int
    {
        return Conf::quota(
            'monetization.free.daily_cv_edit_regenerations',
            'Daily CV edit quota',
            'FREE_DAILY_CV_EDIT_REGENERATIONS',
        );
    }

    public function dailyAnalysisLimit(): ?int
    {
        return Conf::quota(
            'monetization.free.daily_analyses',
            'Daily analysis quota',
            'FREE_DAILY_ANALYSES',
        );
    }

    public function freeImproverSuggestionsLimit(): int
    {
        return Conf::quota(
            'monetization.free.cv_improver_free_suggestions',
            'CV improver quota',
            'FREE_CV_IMPROVER_SUGGESTIONS',
        ) ?? 3;
    }

    public function jobMatchDailyLimit(): int
    {
        $configured = config('monetization.job_match.daily_limit');
        $limit = is_int($configured) || is_string($configured)
            ? filter_var($configured, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($limit !== false) {
            return $limit;
        }

        if (! FailClosed::allowsMissingConfiguration()) {
            $this->jobMatchConfigurationUnavailable('monetization.job_match.daily_limit');
        }

        return 20;
    }

    /** CVs created today, including ones deleted since (`cv_creations`), excluding refunded ones. */
    public function cvGenerationsUsedToday(User $user): int
    {
        return DB::table('cv_creations')
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->whereNull('refunded_at')
            ->count();
    }

    /** Content edit regenerations used today, excluding refunded ones. */
    public function cvEditRegenerationsUsedToday(User $user): int
    {
        return DB::table('cv_edit_regenerations')
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->whereNull('refunded_at')
            ->count();
    }

    public function recordCvCreation(User $user, GeneratedCv $cv): void
    {
        DB::table('cv_creations')->insert([
            'user_id' => $user->id,
            'generated_cv_id' => $cv->id,
            'created_at' => now(),
        ]);
    }

    public function recordEditRegeneration(User $user, GeneratedCv $cv): void
    {
        DB::table('cv_edit_regenerations')->insert([
            'user_id' => $user->id,
            'generated_cv_id' => $cv->id,
            'created_at' => now(),
        ]);
    }

    /**
     * Refunds the latest un-refunded quota row from today for the given CV.
     * Idempotent across repeat calls once the row is marked refunded.
     */
    public function refundQuotaForCv(GeneratedCv $cv, bool $isEditRegeneration = false): bool
    {
        if ($cv->user_id === null) {
            return false;
        }

        $table = $isEditRegeneration ? 'cv_edit_regenerations' : 'cv_creations';

        $rowId = DB::table($table)
            ->where('user_id', $cv->user_id)
            ->where('generated_cv_id', $cv->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->whereNull('refunded_at')
            ->orderByDesc('id')
            ->value('id');

        if ($rowId === null) {
            return false;
        }

        return DB::table($table)
            ->where('id', $rowId)
            ->whereNull('refunded_at')
            ->update(['refunded_at' => now()]) > 0;
    }

    public function analysesUsedToday(User $user): int
    {
        return CvAnalysis::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();
    }

    public function jobMatchesUsedToday(User $user): int
    {
        $start = now()->startOfDay();

        return DB::table('job_matches')
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->copy()->addDay())
            ->count();
    }

    // ------------------------------------------------------------ assertions

    /** Access to existing matches and replays never depends on quota usage. */
    public function assertCanAccessJobMatch(User $user): void
    {
        $this->assertJobMatchConfigured();
        // Validate required configuration even when no new attempt is requested.
        $this->jobMatchDailyLimit();

        // Never use hasFullAccess(): the general rollout switch is not a bypass.
        if (! $this->isSubscribed($user)) {
            throw new SubscriptionRequiredException(
                feature: 'job_match',
                messageKey: 'serverPaywallJobMatch',
            );
        }
    }

    /** Only a new attempt checks quota, under the controller's per-user lock. */
    public function assertCanJobMatch(User $user, bool $checkQuota = true): void
    {
        $this->assertCanAccessJobMatch($user);

        if ($checkQuota && $this->jobMatchesUsedToday($user) >= $this->jobMatchDailyLimit()) {
            throw new HttpException(
                429,
                ServerText::t('serverJobMatchDailyLimit'),
                headers: ['Retry-After' => (string) max(1, (int) now()->diffInSeconds(now()->addDay()->startOfDay()))],
            );
        }
    }

    private function assertJobMatchConfigured(): void
    {
        if (FailClosed::allowsMissingConfiguration()) {
            return;
        }

        if ($this->enforcementSetting() !== true) {
            $this->jobMatchConfigurationUnavailable('monetization.enabled');
        }

        $secret = config('services.revenuecat.webhook_secret');
        if (! is_string($secret) || trim($secret) === '') {
            $this->jobMatchConfigurationUnavailable('services.revenuecat.webhook_secret');
        }
    }

    private function jobMatchConfigurationUnavailable(string $key): never
    {
        FailClosed::unavailable('Job Match', $key);
    }

    public function assertCanDownload(?User $user): void
    {
        if ($this->allowsDownload($user)) {
            return;
        }

        throw new SubscriptionRequiredException(
            feature: 'cv_download',
            messageKey: 'serverPaywallDownload',
            meta: [
                'benefits' => $this->benefits(),
                'benefits_ar' => $this->benefits('ar'),
                'benefits_en' => $this->benefits('en'),
            ],
        );
    }

    public function assertCanEnhance(?User $user): void
    {
        if ($this->allowsEnhancements($user)) {
            return;
        }

        throw new SubscriptionRequiredException(
            feature: 'ai_enhancement',
            messageKey: 'serverPaywallEnhance',
        );
    }

    public function assertCanGenerateCv(?User $user): void
    {
        $this->assertDailyFreeQuota(
            user: $user,
            limit: $this->dailyCvLimit(),
            usedToday: fn (User $u): int => $this->cvGenerationsUsedToday($u),
            feature: 'daily_cv_quota',
            messageKey: 'serverPaywallDailyCvLimit',
        );
    }

    public function assertCanRegenerateCv(?User $user): void
    {
        $this->assertDailyFreeQuota(
            user: $user,
            limit: $this->dailyCvEditLimit(),
            usedToday: fn (User $u): int => $this->cvEditRegenerationsUsedToday($u),
            feature: 'daily_cv_edit_quota',
            messageKey: 'serverPaywallDailyCvEditLimit',
        );
    }

    public function assertCanAnalyze(?User $user): void
    {
        $this->assertDailyFreeQuota(
            user: $user,
            limit: $this->dailyAnalysisLimit(),
            usedToday: fn (User $u): int => $this->analysesUsedToday($u),
            feature: 'daily_analysis_quota',
            messageKey: 'serverPaywallDailyAnalysisLimit',
        );
    }

    /**
     * @param  callable(User): int  $usedToday
     */
    private function assertDailyFreeQuota(
        ?User $user,
        ?int $limit,
        callable $usedToday,
        string $feature,
        string $messageKey,
    ): void {
        if ($this->hasFullAccess($user)) {
            return;
        }

        if ($user === null) {
            return;
        }

        if ($limit === null) {
            if (FailClosed::allowsMissingConfiguration()) {
                return;
            }
            $limit = 0;
        }

        $used = $usedToday($user);
        if ($used < $limit) {
            return;
        }

        throw new SubscriptionRequiredException(
            feature: $feature,
            messageKey: $messageKey,
            params: ['limit' => $limit],
            meta: [
                'limit' => $limit,
                'used' => $used,
                'resets_at' => now()->addDay()->startOfDay()->toISOString(),
            ],
        );
    }

    // --------------------------------------------------------------- catalog

    public function currency(): string
    {
        return (string) config('monetization.currency', 'SAR');
    }

    public function trialDays(): int
    {
        return max(0, (int) config('monetization.trial_days', 0));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function plans(): array
    {
        $currency = $this->currency();
        $defaultMaxFiles = max(1, (int) config('monetization.vault.max_files', 60));
        $defaultMaxStorageBytes = max(1024 * 1024, (int) config('monetization.vault.max_storage_bytes', 500 * 1024 * 1024));

        return array_values(array_map(static function (array $plan) use ($currency, $defaultMaxFiles, $defaultMaxStorageBytes): array {
            $months = max(1, (int) ($plan['period_months'] ?? 1));
            $price = (float) ($plan['price'] ?? 0);
            $trialDays = max(0, (int) ($plan['trial_days'] ?? 0));
            $vaultMaxFiles = max(1, (int) ($plan['vault_max_files'] ?? $defaultMaxFiles));
            $vaultMaxStorageBytes = max(1024 * 1024, (int) ($plan['vault_max_storage_bytes'] ?? $defaultMaxStorageBytes));

            return [
                ...$plan,
                ...self::planLabels($plan),
                'currency' => $currency,
                'price_per_month' => round($price / $months, 2),
                'trial_days' => $trialDays,
                'vault_max_files' => $vaultMaxFiles,
                'vault_max_storage_bytes' => $vaultMaxStorageBytes,
                'vault_max_storage_mb' => (int) round($vaultMaxStorageBytes / (1024 * 1024)),
            ];
        }, (array) config('monetization.plans', [])));
    }

    /**
     * Plan names and badges from the label catalog (#12): `name`/`badge` follow
     * the app language, the _ar/_en pairs serve older app builds.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, ?string>
     */
    private static function planLabels(array $plan): array
    {
        $labels = [];
        foreach (['name', 'badge'] as $field) {
            $key = $plan[$field.'_key'] ?? null;
            $labels[$field] = $key === null ? null : ServerText::t($key);
            $labels[$field.'_ar'] = $key === null ? null : ServerText::t($key, [], 'ar');
            $labels[$field.'_en'] = $key === null ? null : ServerText::t($key, [], 'en');
        }

        return $labels;
    }

    /** @return list<string> */
    private function benefits(?string $language = null): array
    {
        return array_map(fn (string $key) => ServerText::t($key, [], $language), [
            'serverPaywallBenefitPdf',
            'serverPaywallBenefitEnhance',
            'serverPaywallBenefitAnalysis',
            'serverPaywallBenefitUnlimited',
        ]);
    }

    /**
     * Snapshot of the caller's entitlement, embedded in /auth/me so the app can
     * draw the right buttons before it ever hits a 402.
     *
     * @return array<string, mixed>
     */
    public function stateFor(?User $user): array
    {
        $jobMatchAvailable = false;
        $jobMatchLimit = 0;
        try {
            $jobMatchLimit = $this->jobMatchDailyLimit();
            $this->assertJobMatchConfigured();
            $jobMatchAvailable = true;
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 503) {
                throw $exception;
            }
            // Validation already logged critically. Keep auth/catalogue usable
            // with Job Match disabled; the action itself still throws a 503.
        }
        $jobMatchesUsed = $user !== null ? $this->jobMatchesUsedToday($user) : 0;
        $subscribed = $this->isSubscribed($user);
        $enforced = $this->enforcedForSnapshot();
        $full = ! $enforced || $subscribed;

        $state = [
            'enforced' => $enforced,
            'is_subscribed' => $subscribed,
            // Where the access comes from: only 'store' can be managed in Apple's settings.
            'source' => $subscribed ? ($user?->subscription_provider === User::STORE_PROVIDER ? 'store' : 'admin') : null,
            'plan_id' => $user?->subscription_plan_id,
            'expires_at' => $user?->premium_until?->toISOString(),
            'can_download' => $full || $this->freeAllowsDownload(),
            'can_enhance' => $full || $this->freeAllowsEnhancements(),
            'can_view_full_analysis' => $full,
            'job_match_available' => $jobMatchAvailable,
            'can_job_match' => $jobMatchAvailable && $subscribed && $jobMatchesUsed < $jobMatchLimit,
            'jobs_free' => (bool) config('monetization.free.jobs', true),
            'trial_days' => $this->trialDays(),
            'currency' => $this->currency(),
        ];

        $state['quota'] = [
            'cv' => [
                'limit' => $full ? null : $this->dailyCvLimit(),
                'used' => $user !== null && ! $full ? $this->cvGenerationsUsedToday($user) : 0,
            ],
            'cv_edit' => [
                'limit' => $full ? null : $this->dailyCvEditLimit(),
                'used' => $user !== null && ! $full ? $this->cvEditRegenerationsUsedToday($user) : 0,
            ],
            'analysis' => [
                'limit' => $full ? null : $this->dailyAnalysisLimit(),
                'used' => $user !== null && ! $full ? $this->analysesUsedToday($user) : 0,
            ],
            'job_match' => [
                'limit' => $jobMatchLimit,
                'used' => $jobMatchesUsed,
                'resets_at' => now()->addDay()->startOfDay()->toISOString(),
            ],
        ];

        return $state;
    }
}
