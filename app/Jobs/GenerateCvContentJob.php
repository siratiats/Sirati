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
use App\Support\CvMarkdownIdentityBlock;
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

    public function __construct(
        public readonly int $generatedCvId,
        public readonly ?string $expectedUpdatedAt = null,
    ) {
        $this->onQueue(config('services.cv_ai.queue', 'default'));
    }

    public function handle(CvAiProvider $provider, AtsScoringService $scorer): void
    {
        $generatedCv = GeneratedCv::find($this->generatedCvId);
        if ($generatedCv === null) {
            return;
        }

        if ($this->isSuperseded($generatedCv)) {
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

        // Update status via the base query builder so Eloquent does not bump
        // updated_at, keeping isSuperseded() aligned with the dispatch timestamp.
        GeneratedCv::whereKey($generatedCv->id)->toBase()->update([
            'ai_status' => AiStatus::Processing->value,
            'ai_error' => null,
        ]);
        $generatedCv->ai_status = AiStatus::Processing;
        $generatedCv->ai_error = null;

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
            $payload = $generatedCv->form_payload ?? [];
            $markdown = CvMarkdownIdentityBlock::strip(
                $markdown,
                (string) ($payload['full_name'] ?? $generatedCv->full_name ?? ''),
                (string) ($payload['target_job_title'] ?? $generatedCv->target_job_title ?? ''),
                [
                    (string) ($payload['email'] ?? $generatedCv->email ?? ''),
                    (string) ($payload['phone'] ?? $generatedCv->phone ?? ''),
                    (string) ($payload['linkedin'] ?? $generatedCv->linkedin ?? ''),
                ],
            );
            $score = $scorer->score($markdown, $generatedCv->target_job_title);
            $language = ($generatedCv->language ?? 'ar') === 'en' ? 'en' : 'ar';
            $document = $generatedCv->cvDocument()->overlayGeneratedMarkdown(
                $markdown,
                $language,
                isset($output['headline']) ? (string) $output['headline'] : null,
                $generatedCv->form_payload,
            );

            // Re-check before saving: if a newer edit superseded this job while
            // the LLM call was in flight, discard stale output.
            $fresh = GeneratedCv::find($this->generatedCvId);
            if ($fresh === null || $this->isSuperseded($fresh)) {
                return;
            }

            if ($this->expectedUpdatedAt !== null) {
                $affected = GeneratedCv::whereKey($fresh->id)
                    ->where('updated_at', $fresh->getRawOriginal('updated_at'))
                    ->update([
                        'generated_markdown' => $markdown,
                        'document' => json_encode($document->toArray(), JSON_UNESCAPED_UNICODE),
                        'ai_status' => AiStatus::Completed->value,
                        'ai_output' => json_encode($output, JSON_UNESCAPED_UNICODE),
                        'ai_error' => null,
                        'score_total' => $score['total'],
                        'grade' => $score['grade'],
                        'criteria' => json_encode($score['criteria'], JSON_UNESCAPED_UNICODE),
                    ]);
                if ($affected === 0) {
                    return;
                }
            } else {
                $fresh->update([
                    'generated_markdown' => $markdown,
                    'document' => $document->toArray(),
                    'ai_status' => AiStatus::Completed,
                    'ai_output' => $output,
                    'ai_error' => null,
                    'score_total' => $score['total'],
                    'grade' => $score['grade'],
                    'criteria' => $score['criteria'],
                ]);
            }

            $this->notifyUser($fresh, completed: true);
        } catch (AiRefusalException|AiTruncationException $exception) {
            $fresh = GeneratedCv::find($this->generatedCvId);
            if ($fresh !== null && ! $this->isSuperseded($fresh)) {
                $query = GeneratedCv::whereKey($fresh->id)->toBase();
                if ($this->expectedUpdatedAt !== null) {
                    $query->where('updated_at', $fresh->getRawOriginal('updated_at'));
                }
                $affected = $query->update([
                    'ai_status' => AiStatus::Failed->value,
                    'ai_error' => $exception->getMessage(),
                ]);
                if ($affected > 0) {
                    $this->notifyUser($fresh, completed: false);
                }
            }
            $this->reportAiFailure($exception, $startedAt, $generatedCv->user_id);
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
            ->select(['id', 'user_id', 'updated_at'])
            ->find($this->generatedCvId);
        if ($generatedCv === null || $this->isSuperseded($generatedCv)) {
            return;
        }

        $query = GeneratedCv::whereKey($generatedCv->id)->toBase();
        if ($this->expectedUpdatedAt !== null) {
            $query->where('updated_at', $generatedCv->getRawOriginal('updated_at'));
        }
        $affected = $query->update([
            'ai_status' => AiStatus::Failed->value,
            'ai_error' => $exception?->getMessage() ?? 'AI content job failed.',
        ]);

        if ($affected > 0) {
            $this->notifyUser($generatedCv, completed: false);
        }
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

    private function isSuperseded(GeneratedCv $generatedCv): bool
    {
        if ($this->expectedUpdatedAt === null || $generatedCv->updated_at === null) {
            return false;
        }

        return $generatedCv->updated_at->toISOString() !== $this->expectedUpdatedAt;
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
