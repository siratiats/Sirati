<?php

namespace App\Console\Commands;

use App\Models\MobileNotification;
use App\Models\User;
use App\Services\Vault\VaultStorageService;
use App\Support\FailClosed;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Daily Document Vault retention lifecycle manager:
 * 1. Unfreezes any user who has renewed Pro.
 * 2. Freezes expired Pro users (after the 3-day billing retry grace window)
 *    who still hold vault files, setting `vault_delete_after = expires_at + 365 days`.
 * 3. Sends idempotent 30-day & 7-day pre-deletion warnings via MobileNotification.
 * 4. Permanently purges vault files (disk-first, never touching `generated_cvs`)
 *    once `vault_delete_after <= now()`.
 */
class PruneExpiredVaultFilesCommand extends Command
{
    protected $signature = 'vault:prune-expired';

    protected $description = 'Freeze expired Pro document vaults (after grace), send 30d/7d warnings, and auto-delete after 365 days';

    public function handle(VaultStorageService $storage): int
    {
        $now = Carbon::now('UTC');
        $graceDays = config('monetization.vault.billing_grace_days');
        if (! is_int($graceDays) || $graceDays < 0) {
            FailClosed::unavailableForConsole('Document Vault prune', 'VAULT_BILLING_GRACE_DAYS');
        }

        $retentionDays = config('monetization.vault.retention_days');
        if (! is_int($retentionDays) || $retentionDays <= 0) {
            FailClosed::unavailableForConsole('Document Vault prune', 'VAULT_RETENTION_DAYS');
        }

        $graceCutoff = $now->copy()->subDays($graceDays);

        $frozenCount = 0;
        $warnedCount = 0;
        $purgedUsers = 0;
        $purgedFiles = 0;

        // 1. Freeze newly expired users past billing grace who still have vault files.
        User::query()
            ->whereNull('vault_frozen_since')
            ->whereHas('vaultFiles')
            ->where(function ($q) use ($graceCutoff): void {
                $q->where('premium_until', '<=', $graceCutoff)
                    ->orWhere(function ($q2): void {
                        $q2->whereNull('premium_until')->where('is_premium', false);
                    });
            })
            ->chunkById(100, function ($users) use ($now, $retentionDays, &$frozenCount): void {
                foreach ($users as $user) {
                    if ($user->isPremium()) {
                        continue;
                    }
                    $since = $user->premium_until !== null && $user->premium_until->isPast()
                        ? $user->premium_until->copy()->utc()
                        : $now->copy();
                    $deleteAfter = $since->copy()->addDays($retentionDays);
                    $minDeleteAfter = $now->copy()->addDays(30);
                    if ($deleteAfter->lt($minDeleteAfter)) {
                        $deleteAfter = $minDeleteAfter;
                    }
                    $user->forceFill([
                        'vault_frozen_since' => $since,
                        'vault_delete_after' => $deleteAfter,
                    ])->saveQuietly();
                    $frozenCount++;
                }
            });

        // 2. Send 30-day and 7-day pre-deletion warnings.
        $warn30Threshold = $now->copy()->addDays(30);
        $warn7Threshold = $now->copy()->addDays(7);

        User::query()
            ->whereNotNull('vault_delete_after')
            ->where('vault_delete_after', '>', $now)
            ->where('vault_delete_after', '<=', $warn30Threshold)
            ->chunkById(100, function ($users) use ($now, $warn7Threshold, &$warnedCount): void {
                foreach ($users as $user) {
                    if ($user->isPremium()) {
                        $user->forceFill([
                            'vault_frozen_since' => null,
                            'vault_delete_after' => null,
                            'vault_warned_30d_at' => null,
                            'vault_warned_7d_at' => null,
                        ])->saveQuietly();

                        continue;
                    }

                    if ($user->vault_delete_after->lte($warn7Threshold) && $user->vault_warned_7d_at === null) {
                        $this->notifyWarning($user, 7);
                        $user->forceFill([
                            'vault_warned_7d_at' => $now,
                            'vault_warned_30d_at' => $user->vault_warned_30d_at ?? $now,
                        ])->saveQuietly();
                        $warnedCount++;
                    } elseif ($user->vault_delete_after->gt($warn7Threshold) && $user->vault_warned_30d_at === null) {
                        $this->notifyWarning($user, 30);
                        $user->forceFill(['vault_warned_30d_at' => $now])->saveQuietly();
                        $warnedCount++;
                    }
                }
            });

        // 3. Permanently auto-delete vaults past their 365-day retention deadline.
        User::query()
            ->whereNotNull('vault_delete_after')
            ->where('vault_delete_after', '<=', $now)
            ->chunkById(50, function ($users) use ($storage, &$purgedUsers, &$purgedFiles): void {
                foreach ($users as $user) {
                    if ($user->isPremium()) {
                        $user->forceFill([
                            'vault_frozen_since' => null,
                            'vault_delete_after' => null,
                            'vault_warned_30d_at' => null,
                            'vault_warned_7d_at' => null,
                        ])->saveQuietly();

                        continue;
                    }

                    $deleted = $storage->purgeUserVault($user);
                    $purgedUsers++;
                    $purgedFiles += $deleted;
                }
            });

        Log::info('vault.prune_expired.completed', [
            'frozen_users' => $frozenCount,
            'warned_users' => $warnedCount,
            'purged_users' => $purgedUsers,
            'purged_files' => $purgedFiles,
        ]);

        $this->info("Vault prune complete: frozen={$frozenCount}, warned={$warnedCount}, purged_users={$purgedUsers}, purged_files={$purgedFiles}");

        return self::SUCCESS;
    }

    private function notifyWarning(User $user, int $daysRemaining): void
    {
        if (! class_exists(MobileNotification::class)) {
            return;
        }

        try {
            MobileNotification::create([
                'user_id' => $user->id,
                'type' => 'vault_retention_warning',
                'title' => $daysRemaining <= 7
                    ? 'تنبيه أخير: حذف ملفاتك خلال 7 أيام'
                    : 'تنبيه: سيتم حذف ملفات مخزنك خلال 30 يوماً',
                'body' => 'انتهت مدة حفظ ملفاتك المجانية لمدة سنة بعد انتهاء الاشتراك. جدّد اشتراكك في سيرتي المميز الآن للاحتفاظ بها وتنزيلها.',
                'text_params' => [
                    'days_remaining' => $daysRemaining,
                    'delete_after' => $user->vault_delete_after?->toISOString(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to create vault retention warning notification', [
                'user_id' => $user->id,
                'error' => $e::class,
            ]);
        }
    }
}
