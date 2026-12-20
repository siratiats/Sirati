<?php

namespace Database\Seeders;

use App\Models\SubscriptionAuditLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Grants time-bound premium to a named test account for pre-launch validation.
 *
 * Deliberately NOT registered in DatabaseSeeder — `php artisan db:seed` must
 * never grant premium as a side effect. Run it explicitly:
 *
 *   SEED_PREMIUM_EMAIL=tester@example.com SEED_PREMIUM_MONTHS=1 \
 *     php artisan db:seed --class=PremiumTestAccountSeeder
 *
 * Refuses to run outside local/testing (AGENTS.md rule 7 — a grant path that can be
 * triggered by an environment must fail closed outside development). To grant
 * premium in production, use the audited admin route:
 *
 *   POST /admin/users/{user}/grant-premium
 */
class PremiumTestAccountSeeder extends Seeder
{
    private const DEFAULT_MONTHS = 6;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $message = 'PremiumTestAccountSeeder refuses to run outside local/testing environments. '
                .'Use POST /admin/users/{user}/grant-premium instead — it is audited.';
            $this->command?->error($message);

            throw new RuntimeException($message);
        }

        $configuredEmail = config('seeding.premium_test_email');
        $email = is_string($configuredEmail) ? trim($configuredEmail) : '';
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $message = 'PremiumTestAccountSeeder requires a valid email configured via SEED_PREMIUM_EMAIL (seeding.premium_test_email).';
            $this->command?->error($message);

            throw new RuntimeException($message);
        }

        $configuredMonths = config('seeding.premium_test_months', self::DEFAULT_MONTHS);
        $months = is_int($configuredMonths) && $configuredMonths > 0 ? $configuredMonths : self::DEFAULT_MONTHS;
        $expiresAt = now()->addMonths($months);

        $user = User::query()->where('email', $email)->first();
        $created = false;

        if ($user === null) {
            $user = User::query()->create([
                'name' => Str::before($email, '@'),
                'email' => $email,
                'password' => Hash::make(Str::random(32)),
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $created = true;
        }

        $previous = $user->premium_until;

        // premium_until is the entitlement of record. `is_premium` is the legacy
        // boolean being retired — do not write it, or it outlives the column.
        // These fields are intentionally absent from $fillable, hence forceFill.
        $user->forceFill([
            'premium_until' => $expiresAt,
            'subscription_plan_id' => 'internal_test',
            'subscription_provider' => 'admin_override',
            'subscription_external_id' => null,
        ])->save();

        SubscriptionAuditLog::create([
            'user_id' => $user->id,
            'admin_id' => null,
            'action' => 'seeder_grant',
            'reason' => 'Pre-launch validation grant via PremiumTestAccountSeeder',
            'previous_premium_until' => $previous,
            'new_premium_until' => $expiresAt,
            'metadata' => [
                'environment' => app()->environment(),
                'seeder' => self::class,
                'account_created' => $created,
            ],
        ]);

        $this->command?->info(
            ($created ? 'Created and granted' : 'Granted')
            ." premium to {$email} until {$expiresAt->toDayDateTimeString()}."
        );

        if ($created) {
            $this->command?->warn(
                "Account {$email} did not exist and was created with a random password. "
                .'Use the forgot-password flow to set one.'
            );
        }

        $this->command?->line('Revoke with: POST /admin/users/'.$user->id.'/revoke-premium');
    }
}
