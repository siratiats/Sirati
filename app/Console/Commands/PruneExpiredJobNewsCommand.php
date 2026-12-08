<?php

namespace App\Console\Commands;

use App\Models\JobNews;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneExpiredJobNewsCommand extends Command
{
    protected $signature = 'jobs:prune-expired
                            {--days=30 : Delete jobs older than this many days}
                            {--dry-run : Report how many jobs would be deleted without removing them}';

    protected $description = 'Delete job_news rows older than 30 days to keep database storage lean';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $dryRun = (bool) $this->option('dry-run');

        $query = JobNews::query()->where(function ($q) use ($cutoff): void {
            $q->where(function ($inner) use ($cutoff): void {
                $inner->whereNotNull('published_at')
                    ->where('published_at', '<', $cutoff);
            })->orWhere(function ($inner) use ($cutoff): void {
                $inner->whereNull('published_at')
                    ->where('created_at', '<', $cutoff);
            })->orWhere(function ($inner) use ($cutoff): void {
                $inner->whereNotNull('valid_until')
                    ->where('valid_until', '<', $cutoff->toDateString());
            });
        });

        if ($dryRun) {
            $count = $query->count();
            $this->info("Dry run: {$count} job(s) older than {$days} day(s) would be deleted.");

            return self::SUCCESS;
        }

        $deleted = 0;
        $query->chunkById(500, function ($jobs) use (&$deleted): void {
            $ids = $jobs->pluck('id')->all();
            if ($ids !== []) {
                $deleted += JobNews::whereIn('id', $ids)->delete();
            }
        });

        Log::info('Pruned expired job_news rows', [
            'days' => $days,
            'deleted' => $deleted,
        ]);

        $this->info("Deleted {$deleted} job(s) older than {$days} day(s).");

        return self::SUCCESS;
    }
}
