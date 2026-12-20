<?php

namespace App\Console\Commands;

use App\Models\JobNews;
use App\Services\Jobs\ApplyLinkExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class CheckDeadJobLinksCommand extends Command
{
    protected $signature = 'jobs:check-dead-links
                            {--limit=100 : Maximum active jobs to verify per run}
                            {--dry-run : Report dead links without unpublishing them}';

    protected $description = 'Check active job apply URLs and unpublish listings returning permanent 404/410 responses';

    public function handle(ApplyLinkExtractor $applyLinks): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        $jobs = JobNews::query()
            ->active()
            ->whereNotNull('apply_url')
            ->orderByRaw('CASE WHEN link_checked_at IS NULL THEN 0 ELSE 1 END, link_checked_at ASC, id ASC')
            ->limit($limit)
            ->get();

        $checked = 0;
        $dead = 0;
        $unpublished = 0;

        foreach ($jobs as $job) {
            if (! $applyLinks->isAllowedApplyUrl($job->apply_url)) {
                if (! $dryRun) {
                    $job->link_checked_at = now();
                    $job->save();
                }

                continue;
            }

            $checked++;

            $status = null;
            try {
                $response = Http::timeout(5)
                    ->withoutRedirecting()
                    ->withHeaders(['User-Agent' => 'SiratieJobVerifier/1.0 (+https://siratie.com/jobs)'])
                    ->head($job->apply_url);
                $status = $response->status();
            } catch (Throwable) {
                if (! $dryRun) {
                    $job->link_checked_at = now();
                    $job->save();
                }

                continue;
            }

            if ($status === 404 || $status === 410) {
                $dead++;
                if (! $dryRun) {
                    $job->is_published = false;
                    $unpublished++;
                }
            }

            if (! $dryRun) {
                $job->link_checked_at = now();
                $job->save();
            }
        }

        Log::info('Checked active job apply links', [
            'limit' => $limit,
            'dry_run' => $dryRun,
            'checked' => $checked,
            'dead' => $dead,
            'unpublished' => $unpublished,
        ]);

        $this->info(
            $dryRun
                ? "Dry run: checked {$checked} active job(s), found {$dead} dead link(s)."
                : "Checked {$checked} active job(s), found {$dead} dead link(s), unpublished {$unpublished}."
        );

        return self::SUCCESS;
    }
}
