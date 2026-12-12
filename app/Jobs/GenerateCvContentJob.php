<?php

namespace App\Jobs;

use App\Contracts\CvAiProvider;
use App\Cv\CvDocument;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\AiTimeouts;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\Ai\PostGenerationInvariantChecker;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use App\Services\ErrorReporter;
use App\Support\CvMarkdownIdentityBlock;
use App\Support\NotificationText;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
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

        if (! in_array($this->status($generatedCv), [AiStatus::Queued, AiStatus::Processing], true) || $this->isSuperseded($generatedCv)) {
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
            $payload = $generatedCv->form_payload ?? [];
            $isEnhanceFromAnalysis = ($payload['mode'] ?? null) === 'enhance_from_analysis';

            if ($isEnhanceFromAnalysis) {
                $output = $provider->enhanceFromAnalysis($payload);
                $markdown = (string) ($output['cv_markdown'] ?? '');
                if (trim($markdown) !== '') {
                    $check = (new PostGenerationInvariantChecker)->check($markdown, $payload);
                    if (! $check['passed']) {
                        $midFlight = GeneratedCv::find($this->generatedCvId);
                        if ($midFlight === null || $this->status($midFlight) !== AiStatus::Processing || $this->isSuperseded($midFlight)) {
                            return;
                        }
                        Log::warning('ai.enhance_from_analysis.invariant_retry', [
                            'generated_cv_id' => $generatedCv->id,
                            'missing_count' => count($check['all_missing']),
                        ]);
                        try {
                            $retryOutput = $provider->enhanceFromAnalysis([
                                ...$payload,
                                '_invariant_corrections' => $check['all_missing'],
                            ]);
                            if (trim((string) ($retryOutput['cv_markdown'] ?? '')) !== '') {
                                $output = $retryOutput;
                                $markdown = (string) $output['cv_markdown'];
                            }
                        } catch (Throwable $retryException) {
                            Log::warning('ai.enhance_from_analysis.invariant_retry_failed', [
                                'generated_cv_id' => $generatedCv->id,
                                'error_class' => $retryException::class,
                            ]);
                        }
                    }
                }
            } else {
                $output = $provider->generateCv($payload);
                $markdown = (string) ($output['cv_markdown'] ?? '');
                if (trim($markdown) !== '') {
                    $check = (new PostGenerationInvariantChecker)->checkGeneratedCv($markdown, $payload);
                    if (! $check['passed']) {
                        $midFlight = GeneratedCv::find($this->generatedCvId);
                        if ($midFlight === null || $this->status($midFlight) !== AiStatus::Processing || $this->isSuperseded($midFlight)) {
                            return;
                        }
                        Log::warning('ai.generate_cv.invariant_retry', [
                            'generated_cv_id' => $generatedCv->id,
                            'fabricated_count' => count($check['fabricated_metrics']),
                            'missing_count' => count($check['missing_source_metrics']),
                        ]);
                        try {
                            $retryOutput = $provider->generateCv([
                                ...$payload,
                                '_invariant_corrections' => $check['all_issues'],
                            ]);
                            if (trim((string) ($retryOutput['cv_markdown'] ?? '')) !== '') {
                                $output = $retryOutput;
                                $markdown = (string) $output['cv_markdown'];
                            }
                        } catch (Throwable $retryException) {
                            Log::warning('ai.generate_cv.invariant_retry_failed', [
                                'generated_cv_id' => $generatedCv->id,
                                'error_class' => $retryException::class,
                            ]);
                        }
                    }
                }
            }

            if (trim($markdown) === '') {
                // Never mark an empty/echoed reply as a completed CV; retry instead.
                throw new UnexpectedValueException('AI provider returned no cv_markdown.');
            }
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
            $score = $scorer->scoreInput(ScoreInput::fromMarkdownWithIdentity(
                bodyMarkdown: $markdown,
                targetJobTitle: (string) ($payload['target_job_title'] ?? $generatedCv->target_job_title ?? ''),
                fullName: (string) ($payload['full_name'] ?? $generatedCv->full_name ?? ''),
                email: $payload['email'] ?? $generatedCv->email,
                phone: $payload['phone'] ?? $generatedCv->phone,
                linkedin: $payload['linkedin'] ?? $generatedCv->linkedin,
                location: $payload['location'] ?? $generatedCv->location,
                jobDescription: $payload['job_description_input'] ?? $generatedCv->job_description_input,
            ));
            $language = ($generatedCv->language ?? 'ar') === 'en' ? 'en' : 'ar';
            $baseDocument = $generatedCv->ai_output !== null && is_array($generatedCv->form_payload) && $generatedCv->form_payload !== []
                ? CvDocument::fromLegacy([
                    ...$generatedCv->form_payload,
                    'full_name' => $generatedCv->full_name,
                    'email' => $generatedCv->email,
                    'phone' => $generatedCv->phone,
                    'linkedin' => $generatedCv->linkedin,
                    'location' => $generatedCv->location,
                    'target_job_title' => $generatedCv->target_job_title,
                    'language' => $language,
                ])
                : $generatedCv->cvDocument();
            $document = $baseDocument->overlayGeneratedMarkdown(
                $markdown,
                $language,
                isset($output['headline']) ? (string) $output['headline'] : null,
                $generatedCv->form_payload,
            );

            // Re-check before saving: if cancelled, restored, or superseded while
            // the LLM call was in flight, discard stale output.
            $fresh = GeneratedCv::find($this->generatedCvId);
            if ($fresh === null || $this->status($fresh) !== AiStatus::Processing || $this->isSuperseded($fresh)) {
                return;
            }

            if ($this->expectedUpdatedAt !== null) {
                $affected = GeneratedCv::whereKey($fresh->id)
                    ->where('ai_status', AiStatus::Processing->value)
                    ->where('updated_at', $fresh->getRawOriginal('updated_at'))
                    ->update([
                        'generated_markdown' => $markdown,
                        'document' => json_encode($document->toArray(), JSON_UNESCAPED_UNICODE),
                        'ai_status' => AiStatus::Completed->value,
                        'ai_output' => json_encode($output, JSON_UNESCAPED_UNICODE),
                        'ai_error' => null,
                        'score_total' => $score['total'],
                        'grade' => $score['grade'],
                        'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
                        'criteria' => json_encode($score['criteria'], JSON_UNESCAPED_UNICODE),
                    ]);
                if ($affected === 0) {
                    return;
                }
            } else {
                $affected = GeneratedCv::whereKey($fresh->id)
                    ->where('ai_status', AiStatus::Processing->value)
                    ->update([
                        'generated_markdown' => $markdown,
                        'document' => json_encode($document->toArray(), JSON_UNESCAPED_UNICODE),
                        'ai_status' => AiStatus::Completed->value,
                        'ai_output' => json_encode($output, JSON_UNESCAPED_UNICODE),
                        'ai_error' => null,
                        'score_total' => $score['total'],
                        'grade' => $score['grade'],
                        'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
                        'criteria' => json_encode($score['criteria'], JSON_UNESCAPED_UNICODE),
                    ]);
                if ($affected === 0) {
                    return;
                }
                $fresh->refresh();
            }

            $this->notifyUser($fresh, completed: true);
        } catch (AiRefusalException|AiTruncationException $exception) {
            $fresh = GeneratedCv::find($this->generatedCvId);
            if ($fresh !== null && $this->status($fresh) === AiStatus::Processing && ! $this->isSuperseded($fresh)) {
                $query = GeneratedCv::whereKey($fresh->id)
                    ->where('ai_status', AiStatus::Processing->value)
                    ->toBase();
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
            ->select(['id', 'user_id', 'ai_status', 'updated_at'])
            ->find($this->generatedCvId);
        if ($generatedCv === null || ! in_array($this->status($generatedCv), [AiStatus::Queued, AiStatus::Processing], true) || $this->isSuperseded($generatedCv)) {
            return;
        }

        $query = GeneratedCv::whereKey($generatedCv->id)
            ->whereIn('ai_status', [AiStatus::Queued->value, AiStatus::Processing->value])
            ->toBase();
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

    private function status(GeneratedCv $generatedCv): ?AiStatus
    {
        return $generatedCv->ai_status instanceof AiStatus
            ? $generatedCv->ai_status
            : AiStatus::tryFrom((string) $generatedCv->ai_status);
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
