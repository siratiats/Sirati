<?php

namespace App\Jobs;

use App\Models\JobNews;
use App\Services\Jobs\GeminiJobEnricherService;
use App\Services\Notifications\SmartJobAlertService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class EnrichJobNewsWithGeminiJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 45;

    public int $uniqueFor = 300;

    /** @var list<int> */
    public array $backoff = [15, 60];

    public function __construct(public readonly int $jobNewsId)
    {
        $this->onQueue((string) config('gemini_jobs.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return 'enrich-job-news-'.$this->jobNewsId;
    }

    public function handle(GeminiJobEnricherService $enricher, SmartJobAlertService $alerts): void
    {
        $job = JobNews::query()->find($this->jobNewsId);
        if ($job === null || ! $job->is_published) {
            return;
        }

        if (! $enricher->isConfigured() || ! $enricher->shouldEnrich($job)) {
            $alerts->resetBatch();
            $alerts->notifyForJob($job);

            return;
        }

        if ($enricher->enrichJob($job)) {
            $job->refresh();
            if ($job->is_published) {
                $alerts->resetBatch();
                $alerts->notifyForJob($job);
            }

            return;
        }

        if ($this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 15);

            return;
        }

        $job->refresh();
        if ($job->is_published) {
            $alerts->resetBatch();
            $alerts->notifyForJob($job);
        }
    }

    public function failed(Throwable $e): void
    {
        $job = JobNews::query()->find($this->jobNewsId);
        if ($job === null || ! $job->is_published) {
            return;
        }

        $alerts = app(SmartJobAlertService::class);
        $alerts->resetBatch();
        $alerts->notifyForJob($job);
    }
}
