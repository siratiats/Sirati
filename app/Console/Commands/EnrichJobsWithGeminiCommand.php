<?php

namespace App\Console\Commands;

use App\Models\JobNews;
use App\Services\Jobs\GeminiJobEnricherService;
use Illuminate\Console\Command;

class EnrichJobsWithGeminiCommand extends Command
{
    protected $signature = 'jobs:enrich-gemini
        {--limit=30 : Maximum number of eligible jobs to enrich in this run}
        {--force : Also consider structured feeds whose titles look clean}
        {--re-enrich : Re-enrich previously enriched published jobs (resets ai_enriched_at before enriching)}
        {--test : Run a single dry-run extraction on a sample messy Arabic post without writing to the database}
        {--model= : Temporarily override gemini_jobs.model for this run}';

    protected $description = 'Enrich unenriched job listings (titles & descriptions) using the dedicated Gemini jobs pipeline';

    public function handle(GeminiJobEnricherService $enricher): int
    {
        if (is_string($this->option('model')) && trim($this->option('model')) !== '') {
            config(['gemini_jobs.model' => trim($this->option('model'))]);
        }

        if (! $enricher->isConfigured()) {
            $this->error('Gemini jobs pipeline is not configured. Set GEMINI_API_KEY (or GEMINI_JOBS_API_KEY) in .env.');

            return self::FAILURE;
        }

        if ($this->option('test')) {
            $sample = "الأحد 8 ديسمبر 2026\n🔥 عاجل شركة التقنية الطبية تعلن عن حاجتها لممرض عام للعمل في الرياض خبرة سنتين #وظائف_الرياض #وظائف_صحية";
            $result = $enricher->extract($sample, 'الأحد 8 ديسمبر 2026');
            if ($result === null) {
                $this->error('Gemini dry-run failed: '.($enricher->lastError() ?? 'Unknown error'));

                return self::FAILURE;
            }
            $this->info('Gemini dry-run succeeded:');
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $force = (bool) $this->option('force');
        $reEnrich = (bool) $this->option('re-enrich');

        $query = JobNews::query()
            ->where('is_published', true)
            ->latest('published_at')
            ->latest('id');

        if ($reEnrich) {
            $query->whereNotNull('ai_enriched_at');
        } else {
            $query->whereNull('ai_enriched_at');
        }

        $candidates = $query->limit($limit * 3)->get();

        $processed = 0;
        $enriched = 0;
        $skipped = 0;

        foreach ($candidates as $job) {
            if ($processed >= $limit) {
                break;
            }

            if ($reEnrich) {
                $job->ai_enriched_at = null;
            }

            if (! $force && ! $enricher->shouldEnrich($job)) {
                $skipped++;
                continue;
            }

            $processed++;
            if ($enricher->enrichJob($job)) {
                $enriched++;
            }
        }

        $this->info("Gemini job enrichment complete: enriched={$enriched}, processed={$processed}, skipped_structured={$skipped}.");

        return self::SUCCESS;
    }
}
