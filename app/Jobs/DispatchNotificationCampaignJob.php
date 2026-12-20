<?php

namespace App\Jobs;

use App\Models\NotificationCampaign;
use App\Services\Notifications\NotificationCampaignService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchNotificationCampaignJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 150;

    public function __construct(public readonly int $campaignId) {}

    public function handle(NotificationCampaignService $service): void
    {
        $campaign = NotificationCampaign::query()->find($this->campaignId);
        if ($campaign === null) {
            return;
        }

        if ($campaign->status === NotificationCampaign::STATUS_SENT) {
            return;
        }

        $service->processCampaign($campaign);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[NotificationCampaign] Dispatch job failed permanently', [
            'campaign_id' => $this->campaignId,
            'error' => $exception->getMessage(),
        ]);

        $campaign = NotificationCampaign::query()->find($this->campaignId);
        if ($campaign === null) {
            return;
        }

        if (in_array($campaign->status, [NotificationCampaign::STATUS_SENT, NotificationCampaign::STATUS_COMPLETED], true)) {
            return;
        }

        $nextStatus = ((int) $campaign->sent_count > 0 || (int) $campaign->delivered > 0)
            ? 'partial'
            : 'failed';

        $campaign->forceFill([
            'status' => $nextStatus,
        ])->save();
    }
}
