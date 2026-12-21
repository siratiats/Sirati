<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecordJobShareClick implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Append-only telemetry: never retry to avoid double-counting clicks or
    // clogging the default queue with non-critical writes.
    public int $tries = 1;

    public int $timeout = 15;

    public function __construct(
        public readonly ?int $jobNewsId,
        public readonly string $event,
        public readonly ?string $refCode,
        public readonly ?string $utmSource,
        public readonly string $platform,
        public readonly string $createdAt,
    ) {}

    public function handle(): void
    {
        try {
            DB::table('job_share_clicks')->insert([
                'job_news_id' => $this->jobNewsId,
                'event' => $this->event,
                'ref_code' => $this->refCode,
                'utm_source' => $this->utmSource,
                'platform' => $this->platform,
                'created_at' => $this->createdAt,
            ]);
        } catch (Throwable $exception) {
            Log::warning('[JobShareClick] Failed to persist click telemetry', [
                'job_news_id' => $this->jobNewsId,
                'event' => $this->event,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
