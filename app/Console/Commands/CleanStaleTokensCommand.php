<?php

namespace App\Console\Commands;

use App\Models\UserFcmToken;
use Illuminate\Console\Command;

class CleanStaleTokensCommand extends Command
{
    protected $signature = 'fcm:clean-tokens {--days=90 : Deactivate tokens not seen in this many days}';

    protected $description = 'Deactivate FCM tokens that have not been seen recently';

    public function handle(): int
    {
        $rawDays = $this->option('days');
        if (is_bool($rawDays) || (! is_int($rawDays) && ! is_string($rawDays))) {
            $this->error('Invalid --days value. Must be a positive integer.');

            return self::FAILURE;
        }

        $daysString = (string) $rawDays;
        if (preg_match('/\A[1-9]\d*\z/', $daysString) !== 1) {
            $this->error("Invalid --days value [{$daysString}]. Must be a positive integer.");

            return self::FAILURE;
        }

        $days = filter_var($daysString, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error("Invalid --days value [{$daysString}]. Must be a positive integer.");

            return self::FAILURE;
        }

        $count = UserFcmToken::where('is_active', true)
            ->where('last_seen_at', '<', now()->subDays($days))
            ->update(['is_active' => false]);

        $this->info("Deactivated {$count} stale FCM tokens (not seen in >{$days} days).");

        return self::SUCCESS;
    }
}
