<?php

namespace App\Jobs;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\AiTimeouts;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\AtsScoringService;
use App\Services\ErrorReporter;
use App\Support\NotificationText;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class GenerateCvContentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = AiTimeouts::JOB_SECONDS;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30];

    public function __construct(public readonly int $generatedCvId)
    {
        $this->onQueue(config('services.cv_ai.queue', 'default'));
    }

    public function handle(CvAiProvider $provider, AtsScoringService $scorer): void
    {
        $generatedCv = GeneratedCv::find($this->generatedCvId);
        if ($generatedCv === null) {
            return;
        }

        $startedAt = hrtime(true);

        if (! $provider->isConfigured()) {
            $exception = new RuntimeException('AI provider is not configured.');
            $generatedCv->update([
                'ai_status' => AiStatus::Failed,
                'ai_error' => $exception->getMessage(),
            ]);
            $this->reportAiFailure($exception, $startedAt, $generatedCv->user_id);

            return;
        }

        $generatedCv->update([
            'ai_status' => AiStatus::Processing,
            'ai_error' => null,
        ]);

        // Set a lightweight user stub from the FK-guaranteed user_id so
        // Auth::id() in AiCallLog works without a redundant SELECT on `users`.
        if ($generatedCv->user_id !== null) {
            Auth::setUser((new User)->forceFill(['id' => $generatedCv->user_id]));
        }

        try {
            $output = $provider->generateCv($generatedCv->form_payload ?? []);
            $markdown = (string) ($output['cv_markdown'] ?? '');
            if (trim($markdown) === '') {
                // Never mark an empty/echoed reply as a completed CV; retry instead.
                throw new UnexpectedValueException('AI provider returned no cv_markdown.');
            }
            $score = $scorer->score($markdown, $generatedCv->target_job_title);
            $language = ($generatedCv->language ?? 'ar') === 'en' ? 'en' : 'ar';
            $document = $generatedCv->cvDocument()->overlayGeneratedMarkdown(
                $markdown,
                $language,
                isset($output['headline']) ? (string) $output['headline'] : null,
                $generatedCv->form_payload,
            );

            $generatedCv->update([
                'generated_markdown' => $markdown,
                'document' => $document->toArray(),
                'ai_status' => AiStatus::Completed,
                'ai_output' => $output,
                'ai_error' => null,
                'score_total' => $score['total'],
                'grade' => $score['grade'],
                'criteria' => $score['criteria'],
            ]);

            $this->notifyUser($generatedCv, completed: true);
        } catch (AiRefusalException|AiTruncationException $exception) {
            $generatedCv->update([
                'ai_status' => AiStatus::Failed,
                'ai_error' => $exception->getMessage(),
            ]);
            $this->reportAiFailure($exception, $startedAt, $generatedCv->user_id);
            $this->notifyUser($generatedCv, completed: false);
        } catch (Throwable $exception) {
            // Stay in processing so clients keep polling until Laravel
            // exhausts retries and failed() marks the record.
            $this->reportAiFailure($exception, $startedAt, $generatedCv->user_id);

            throw $exception;
        } finally {
            Auth::forgetGuards();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $generatedCv = GeneratedCv::query()
            ->select(['id', 'user_id'])
            ->find($this->generatedCvId);
        if ($generatedCv === null) {
            return;
        }

        GeneratedCv::whereKey($generatedCv->id)->update([
            'ai_status' => AiStatus::Failed->value,
            'ai_error' => $exception?->getMessage() ?? 'AI content job failed.',
        ]);

        $this->notifyUser($generatedCv, completed: false);
    }

    private function notifyUser(GeneratedCv $generatedCv, bool $completed): void
    {
        if ($generatedCv->user_id === null) {
            return;
        }

        // Rendered at send time in the user's notification language (#12).
        $text = $completed
            ? new NotificationText('serverNotifyCvReadyTitle', 'serverNotifyCvReadyBody')
            : new NotificationText('serverNotifyCvFailedTitle', 'serverNotifyCvFailedBody');

        try {
            SendPushNotificationJob::dispatch(
                $generatedCv->user_id,
                $text->title(),
                $text->body(),
                $completed ? 'cv_ready' : 'cv_failed',
                'screen',
                'my-cvs/'.$generatedCv->id,
                ['generated_cv_id' => (string) $generatedCv->id],
                $text->toArray(),
            );
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function reportAiFailure(Throwable $exception, int $startedAt, ?int $userId): void
    {
        $provider = CachedCvAiProvider::activeProvider();

        app(ErrorReporter::class)->captureAiFailure(
            exception: $exception,
            operation: 'generate_cv',
            model: CachedCvAiProvider::modelForProvider($provider),
            durationMs: (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000)),
            userId: $userId,
        );
    }
}
