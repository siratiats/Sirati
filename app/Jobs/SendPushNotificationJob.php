<?php

namespace App\Jobs;

use App\Models\NotificationDecision;
use App\Models\User;
use App\Services\FirebaseNotificationService;
use App\Services\Notifications\NotificationPreferenceService;
use App\Support\NotificationText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A retry cannot tell whether FCM already delivered, so it would push twice.
    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $userId,
        public readonly string $title,
        public readonly string $body,
        public readonly string $type = 'info',
        public readonly ?string $actionType = null,
        public readonly ?string $actionUrl = null,
        public readonly array $data = [],
        // NotificationText::toArray(): when set, title/body are rendered at send
        // time in the user's notification language (#12).
        public readonly ?array $text = null,
    ) {}

    public function handle(FirebaseNotificationService $service): void
    {
        $decision = $this->decision();
        if ($decision !== null && $decision->status !== 'queued') {
            return;
        }

        $user = User::find($this->userId);

        if (! $user) {
            Log::warning('[FCM Job] User not found', ['user_id' => $this->userId]);
            $this->closeDecision($decision, false, 'user_missing');

            return;
        }

        $text = NotificationText::fromArray($this->text);
        $language = $text === null ? null : app(NotificationPreferenceService::class)->forUser($user)->language;

        try {
            $result = $service->createAndSendToUser(
                user: $user,
                title: $text?->title($language) ?? $this->title,
                body: $text?->body($language) ?? $this->body,
                type: $this->type,
                actionType: $this->actionType,
                actionUrl: $this->actionUrl,
                data: $this->data,
                text: $text,
            );
        } catch (Throwable $exception) {
            $this->closeDecision($decision, false, 'send_exception');

            throw $exception;
        }

        $delivered = (int) ($result['successes'] ?? 0) > 0;
        $notificationId = isset($result['notification_id']) ? (int) $result['notification_id'] : null;
        $this->closeDecision($decision, $delivered, $delivered ? null : 'fcm_no_success', $notificationId);

        if ($decision !== null && $delivered) {
            app(NotificationPreferenceService::class)->recordPushSent($user);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[FCM Job] Failed to send push notification', [
            'user_id' => $this->userId,
            'title' => $this->title,
            'error' => $exception->getMessage(),
        ]);

        $this->closeDecision($this->decision(), false, 'job_failed');
    }

    private function decision(): ?NotificationDecision
    {
        $id = $this->data['decision_id'] ?? null;

        return $id === null ? null : NotificationDecision::query()->find((int) $id);
    }

    private function closeDecision(
        ?NotificationDecision $decision,
        bool $delivered,
        ?string $reason,
        ?int $mobileNotificationId = null,
    ): void {
        if ($decision === null) {
            return;
        }

        $updates = [
            'status' => $delivered ? 'accepted' : 'failed',
            'accepted_at' => $delivered ? now() : null,
            'failed_at' => $delivered ? null : now(),
            'skip_reason' => $reason,
        ];
        if ($mobileNotificationId !== null) {
            $updates['mobile_notification_id'] = $mobileNotificationId;
        }

        NotificationDecision::query()
            ->whereKey($decision->id)
            ->where('status', 'queued')
            ->update($updates);
    }
}
