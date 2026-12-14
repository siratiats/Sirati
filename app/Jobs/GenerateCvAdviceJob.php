<?php

namespace App\Jobs;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Models\CvAnalysis;
use App\Services\Ai\AiTimeouts;
use App\Services\Ai\AnalysisAdviceResultGuard;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\AtsScoringService;
use App\Services\ErrorReporter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class GenerateCvAdviceJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = AiTimeouts::JOB_SECONDS;

    public int $uniqueFor = 300;

    /**
     * @var list<int>
     */
    public array $backoff = [10, 30];

    public function __construct(public readonly int $analysisId)
    {
        $this->onQueue(config('services.cv_ai.queue', 'default'));
    }

    public function uniqueId(): string
    {
        return (string) $this->analysisId;
    }

    public function handle(CvAiProvider $provider, AtsScoringService $scorer): void
    {
        $analysis = CvAnalysis::find($this->analysisId);
        if ($analysis === null) {
            return;
        }

        $startedAt = hrtime(true);

        $analysis->update([
            'ai_status' => AiStatus::Processing,
            'ai_error' => null,
        ]);

        if (! $provider->isConfigured()) {
            $exception = new RuntimeException('AI provider is not configured.');
            $analysis->update([
                'ai_status' => AiStatus::Failed,
                'ai_error' => $exception->getMessage(),
            ]);
            $this->reportAiFailure($exception, $startedAt, $analysis->user_id);

            return;
        }

        if ($analysis->user !== null) {
            Auth::setUser($analysis->user);
        }

        try {
            // Reuse the persisted deterministic score when present to avoid redundant
            // re-scoring; include `category_label` so cache keys match `AtsScoringService::score()`.
            $jobDescription = $analysis->job_description_input;
            $category = (string) ($analysis->category ?? 'general');
            $score = is_array($analysis->criteria) && $analysis->criteria !== []
                ? [
                    'total' => (int) $analysis->score_total,
                    'grade' => (string) $analysis->grade,
                    'scorer_version' => $analysis->scorer_version ?? AtsScoringService::SCORER_VERSION,
                    'job_match' => $analysis->job_match,
                    'keyword_source' => $analysis->keyword_source ?? 'category',
                    'category' => $category,
                    'category_label' => AtsScoringService::categoryLabel($category),
                    'criteria' => $analysis->criteria,
                    'strengths' => $analysis->strengths ?? [],
                    'weaknesses' => $analysis->weaknesses ?? [],
                    'keywords_found' => $analysis->keywords_found ?? [],
                    'keywords_missing' => $analysis->keywords_missing ?? [],
                    'quick_wins' => $analysis->quick_wins ?? [],
                ]
                : $scorer->score(
                    $analysis->resume_text,
                    $analysis->target_job_title,
                    null,
                    $jobDescription,
                );

            $feedback = AnalysisAdviceResultGuard::enforce($provider->analysisAdvice(
                $score,
                $analysis->resume_text,
                $analysis->target_job_title,
                $jobDescription,
            ));

            $analysis->update([
                'ai_status' => AiStatus::Completed,
                'ai_feedback' => $feedback,
                'ai_error' => null,
            ]);
        } catch (AiRefusalException|AiTruncationException $exception) {
            $analysis->update([
                'ai_status' => AiStatus::Failed,
                'ai_error' => $exception->getMessage(),
            ]);
            $this->reportAiFailure($exception, $startedAt, $analysis->user_id);
        } catch (Throwable $exception) {
            // Stay in processing so clients keep polling until Laravel
            // exhausts retries and failed() marks the record.
            $this->reportAiFailure($exception, $startedAt, $analysis->user_id);

            throw $exception;
        } finally {
            Auth::forgetGuards();
        }
    }

    public function failed(?Throwable $exception): void
    {
        CvAnalysis::whereKey($this->analysisId)->update([
            'ai_status' => AiStatus::Failed->value,
            'ai_error' => $exception?->getMessage() ?? 'AI advice job failed.',
        ]);
    }

    private function reportAiFailure(Throwable $exception, int $startedAt, ?int $userId): void
    {
        $provider = CachedCvAiProvider::activeProvider();
        $model = CachedCvAiProvider::modelForProvider($provider);

        Log::error('ai.analysis_advice.failed', [
            'analysis_id' => $this->analysisId,
            'provider' => $provider,
            'model' => $model,
            'error_class' => $exception::class,
            'truncated' => $exception instanceof AiTruncationException,
        ]);

        app(ErrorReporter::class)->captureAiFailure(
            exception: $exception,
            operation: 'analysis_advice',
            model: $model,
            durationMs: (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000)),
            userId: $userId,
        );
    }
}
