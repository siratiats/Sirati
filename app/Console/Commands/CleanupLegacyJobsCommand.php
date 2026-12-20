<?php

namespace App\Console\Commands;

use App\Models\JobNews;
use App\Services\Jobs\ApplyLinkExtractor;
use App\Services\JobsImportService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CleanupLegacyJobsCommand extends Command
{
    protected $signature = 'jobs:cleanup-legacy
                            {--days=30 : Delete jobs older than this many days}
                            {--include-unformatted : Also delete jobs containing raw HTML or not yet formatted}
                            {--dry-run : Report counts without deleting}';

    protected $description = 'Delete legacy, non-direct, expired, or unformatted job_news rows in chunks';

    /** Active job_news source values that must never be purged as legacy. */
    public const ACTIVE_SOURCES = [
        'direct',
        JobsImportService::SOURCE_MANUAL,
        JobsImportService::SOURCE_UPLOAD,
        JobsImportService::SOURCE_SHEET,
        'Saudi Aggregator',
    ];

    public function handle(ApplyLinkExtractor $extractor): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $includeUnformatted = (bool) $this->option('include-unformatted');
        $dryRun = (bool) $this->option('dry-run');

        $scanned = 0;
        $matched = 0;
        $deleted = 0;
        $reasons = [
            'non_direct' => 0,
            'no_direct_apply' => 0,
            'expired' => 0,
            'unformatted' => 0,
        ];

        JobNews::query()
            ->orderBy('id')
            ->chunkById(500, function ($jobs) use (
                $extractor,
                $cutoff,
                $includeUnformatted,
                $dryRun,
                &$scanned,
                &$matched,
                &$deleted,
                &$reasons,
            ): void {
                $idsToDelete = [];

                foreach ($jobs as $job) {
                    $scanned++;
                    $delete = false;

                    if (! in_array(trim((string) ($job->source ?? '')), self::ACTIVE_SOURCES, true)) {
                        $reasons['non_direct']++;
                        $delete = true;
                    }

                    $hasValidUrl = $job->apply_url !== null && $extractor->isAllowedApplyUrl($job->apply_url);
                    $hasEmail = trim((string) ($job->apply_email ?? '')) !== '';
                    if (! $hasValidUrl && ! $hasEmail) {
                        $reasons['no_direct_apply']++;
                        $delete = true;
                    }

                    $timestamp = $job->published_at ?? $job->created_at;
                    if ($timestamp !== null && $timestamp->lt($cutoff)) {
                        $reasons['expired']++;
                        $delete = true;
                    }

                    if ($includeUnformatted) {
                        $body = (string) ($job->body ?? '');
                        $hasRawHtml = preg_match('/<[a-z][^>]*>|&lt;/i', $body) === 1;
                        $hasMarkdown = preg_match('/^#{1,4}\s+/m', $body) === 1
                            || preg_match('/^[-*•]\s+/mu', $body) === 1;

                        if ($hasRawHtml || ($job->ai_enriched_at === null && ! $hasMarkdown)) {
                            $reasons['unformatted']++;
                            $delete = true;
                        }
                    }

                    if ($delete) {
                        $matched++;
                        $idsToDelete[] = $job->id;
                    }
                }

                if (! $dryRun && $idsToDelete !== []) {
                    $deleted += JobNews::query()->whereIn('id', $idsToDelete)->delete();
                }
            });

        $breakdown = sprintf(
            'scanned=%d, non_direct=%d, no_direct_apply=%d, expired=%d, unformatted=%d',
            $scanned,
            $reasons['non_direct'],
            $reasons['no_direct_apply'],
            $reasons['expired'],
            $reasons['unformatted'],
        );

        if ($dryRun) {
            $this->info("Dry run: {$matched} legacy job(s) would be deleted ({$breakdown}).");

            return self::SUCCESS;
        }

        Log::info('Cleaned up legacy job_news rows', [
            'days' => $days,
            'include_unformatted' => $includeUnformatted,
            'deleted' => $deleted,
            'scanned' => $scanned,
            'reasons' => $reasons,
        ]);

        $this->info("Deleted {$deleted} legacy job(s) ({$breakdown}).");

        return self::SUCCESS;
    }
}
