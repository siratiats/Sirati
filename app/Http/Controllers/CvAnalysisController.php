<?php

namespace App\Http\Controllers;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Enums\ResumeClassification;
use App\Http\Requests\Cv\StoreCvAnalysisRequest;
use App\Http\Resources\CvAnalysisResource;
use App\Jobs\GenerateCvAdviceJob;
use App\Models\CvAnalysis;
use App\Models\User;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\Ats\EnhancementGapsBuilder;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use App\Services\CvTextExtractor;
use App\Services\ErrorReporter;
use App\Services\I18n\ServerText;
use App\Services\ResumeClassifier;
use App\Services\Subscriptions\SubscriptionGate;
use App\Support\Idempotency;
use App\Support\SignedRecordAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class CvAnalysisController extends Controller
{
    public function indexApi(Request $request)
    {
        $perPage = min(50, max(1, (int) $request->integer('per_page', 20)));

        return CvAnalysisResource::collection(
            $request->user()->cvAnalyses()->latest()->paginate($perPage)
        );
    }

    public function create(Request $request)
    {
        return view('analyses.create', [
            'demo' => $request->boolean('demo') ? $this->demoCv() : [],
        ]);
    }

    public function store(StoreCvAnalysisRequest $request, CvTextExtractor $extractor, AtsScoringService $scorer, CvAiProvider $openAi)
    {
        $isGuest = $request->user() === null;
        if (! $isGuest) {
            app(SubscriptionGate::class)->assertCanAnalyze($request->user());
        }
        $queueAi = ! $isGuest;
        $prepared = $this->prepareAnalysisAttributes(
            request: $request,
            extractor: $extractor,
            scorer: $scorer,
            openAi: $openAi,
            queueAi: $queueAi,
            skipAi: $isGuest,
        );

        if ($isGuest) {
            $analysis = Idempotency::firstOrCreate($request, CvAnalysis::query(), fn () => CvAnalysis::create($prepared));
            assert($analysis instanceof CvAnalysis);
            $analysis->classification_warning = null;
        } else {
            // Hold the per-user lock ONLY for the fast quota + insert step (never across extraction).
            $analysis = DB::transaction(function () use ($request, $prepared): CvAnalysis {
                $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                app(SubscriptionGate::class)->assertCanAnalyze($user);

                $created = Idempotency::firstOrCreate($request, CvAnalysis::query(), fn () => CvAnalysis::create($prepared));
                assert($created instanceof CvAnalysis);

                return $created;
            });
            $analysis->classification_warning = null;
        }

        if ($analysis->wasRecentlyCreated && $analysis->ai_status === AiStatus::Queued) {
            GenerateCvAdviceJob::dispatch($analysis->id)->afterCommit();
        }

        return redirect()->to(SignedRecordAccess::temporaryUrl('analyses.show', [
            'analysis' => $analysis,
        ]));
    }

    public function storeApi(StoreCvAnalysisRequest $request, CvTextExtractor $extractor, AtsScoringService $scorer, CvAiProvider $openAi)
    {
        $existing = Idempotency::find($request, CvAnalysis::query());
        if ($existing instanceof CvAnalysis) {
            return new CvAnalysisResource($existing);
        }

        // Fast-path quota pre-check before slow PDF/OCR/LLM I/O.
        app(SubscriptionGate::class)->assertCanAnalyze($request->user());

        $queueAi = $request->header('X-Sirati-Async') === '1';
        $prepared = $this->prepareAnalysisAttributes($request, $extractor, $scorer, $openAi, $queueAi);

        // Hold the per-user lock ONLY for the fast idempotency + quota + insert step.
        [$analysis, $replayed] = DB::transaction(function () use ($request, $prepared): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            $existing = Idempotency::find($request, CvAnalysis::query());
            if ($existing instanceof CvAnalysis) {
                return [$existing, true];
            }

            app(SubscriptionGate::class)->assertCanAnalyze($user);

            $analysis = Idempotency::firstOrCreate($request, CvAnalysis::query(), fn () => CvAnalysis::create($prepared));
            assert($analysis instanceof CvAnalysis);

            return [$analysis, ! $analysis->wasRecentlyCreated];
        });

        if ($replayed) {
            return new CvAnalysisResource($analysis);
        }

        if ($analysis->wasRecentlyCreated && $analysis->ai_status === AiStatus::Queued) {
            GenerateCvAdviceJob::dispatch($analysis->id);
        }

        // TODO: Remove the synchronous compatibility path only after old app
        // installs that omit X-Sirati-Async have drained from production.

        return (new CvAnalysisResource($analysis))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, CvAnalysis $analysis)
    {
        SignedRecordAccess::authorize($request, $analysis);

        return view('analyses.show', compact('analysis'));
    }

    public function showApi(Request $request, CvAnalysis $analysis, CvAiProvider $openAi)
    {
        $this->authorizeApiAccess($request, $analysis);

        // If AI advice was deferred while the user was on the free tier and they
        // have since upgraded to Pro, atomically queue it on demand.
        if (
            $analysis->ai_status === AiStatus::NotConfigured
            && $analysis->ai_feedback === null
            && filled($analysis->resume_text)
            && $openAi->isConfigured()
            && app(SubscriptionGate::class)->allowsFullAnalysis($request->user())
        ) {
            $updated = CvAnalysis::whereKey($analysis->id)
                ->where('ai_status', AiStatus::NotConfigured->value)
                ->update(['ai_status' => AiStatus::Queued->value]);

            if ($updated === 1) {
                $analysis->refresh();
                GenerateCvAdviceJob::dispatch($analysis->id)->afterCommit();
            }
        }

        return new CvAnalysisResource($analysis);
    }

    public function enhancementGapsApi(Request $request, CvAnalysis $analysis, EnhancementGapsBuilder $builder)
    {
        $this->authorizeApiAccess($request, $analysis);

        return response()->json([
            'data' => $builder->build($analysis),
        ]);
    }

    private function createAnalysis(
        StoreCvAnalysisRequest $request,
        CvTextExtractor $extractor,
        AtsScoringService $scorer,
        CvAiProvider $openAi,
        bool $queueAi = false,
        bool $skipAi = false,
    ): CvAnalysis {
        $attributes = $this->prepareAnalysisAttributes($request, $extractor, $scorer, $openAi, $queueAi, $skipAi);

        $analysis = Idempotency::firstOrCreate($request, CvAnalysis::query(), fn () => CvAnalysis::create($attributes));

        assert($analysis instanceof CvAnalysis);

        $analysis->classification_warning = null;

        return $analysis;
    }

    /**
     * Runs PDF extraction, resume classification, ATS scoring, and optional
     * sync AI advice outside any DB transaction/lock.
     *
     * @return array<string, mixed>
     */
    private function prepareAnalysisAttributes(
        StoreCvAnalysisRequest $request,
        CvTextExtractor $extractor,
        AtsScoringService $scorer,
        CvAiProvider $openAi,
        bool $queueAi = false,
        bool $skipAi = false,
    ): array {
        $validated = $request->validated();

        $extracted = $extractor->extract($request, allowAiFallback: ! $skipAi);

        $classification = (new ResumeClassifier)->classify($extracted['text'], $openAi);

        if ($classification === ResumeClassification::NotResume || $classification === ResumeClassification::Uncertain) {
            throw ValidationException::withMessages([
                'resume_text' => ServerText::t('serverAnalysisNotResume'),
            ]);
        }

        $jobDescription = $validated['job_description'] ?? null;
        $score = $scorer->scoreInput(new ScoreInput(
            resumeText: $extracted['text'],
            targetJobTitle: $validated['target_job_title'],
            jobDescription: $jobDescription,
        ));
        $aiStatus = AiStatus::NotConfigured;
        $aiFeedback = null;
        $aiError = null;

        // Skip spending AI tokens when monetization hides AI feedback for free users.
        // Setting AiStatus::NotConfigured prevents mobile clients from polling a job that won't run.
        $aiFeedbackAllowed = $request->user() === null
            ? ! $skipAi
            : (app(SubscriptionGate::class)->allowsFullAnalysis($request->user())
                || (bool) config('monetization.free.analysis.ai_feedback', false));

        if (! $skipAi && $aiFeedbackAllowed && $openAi->isConfigured()) {
            if ($queueAi) {
                $aiStatus = AiStatus::Queued;
            } else {
                $startedAt = hrtime(true);

                try {
                    $aiFeedback = $openAi->analysisAdvice($score, $extracted['text'], $validated['target_job_title'], $jobDescription);
                    $aiStatus = AiStatus::Completed;
                } catch (Throwable $exception) {
                    $aiStatus = AiStatus::Failed;
                    $aiError = $exception->getMessage();
                    $provider = CachedCvAiProvider::activeProvider();

                    app(ErrorReporter::class)->captureAiFailure(
                        exception: $exception,
                        operation: 'analysis_advice',
                        model: CachedCvAiProvider::modelForProvider($provider),
                        durationMs: (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000)),
                        userId: $request->user()?->id,
                    );
                }
            }
        }

        return [
            'user_id' => $request->user()?->id,
            'idempotency_key' => Idempotency::key($request),
            'target_job_title' => $validated['target_job_title'],
            'job_description_input' => $jobDescription,
            'original_filename' => $extracted['filename'],
            'input_method' => $extracted['input_method'],
            'resume_text' => $extracted['text'],
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
            'job_match' => $score['job_match'],
            'keyword_source' => $score['keyword_source'],
            'category' => $score['category'] ?? 'general',
            'criteria' => $score['criteria'],
            'strengths' => $score['strengths'],
            'weaknesses' => $score['weaknesses'],
            'keywords_found' => $score['keywords_found'],
            'keywords_missing' => $score['keywords_missing'],
            'quick_wins' => $score['quick_wins'],
            'ai_status' => $aiStatus,
            'ai_feedback' => $aiFeedback,
            'ai_error' => $aiError,
        ];
    }

    private function authorizeApiAccess(Request $request, CvAnalysis $analysis): void
    {
        abort_unless($analysis->user_id === $request->user()->id, 404);
    }

    private function demoCv(): array
    {
        return [
            'target_job_title' => 'Laravel Backend Developer',
            'resume_text' => <<<'CV'
Salem Sayer
Laravel Backend Developer
salem@example.com | +966 59 189 0300 | linkedin.com/in/salem

Summary
Backend Developer with 5+ years of experience building Laravel API platforms, SQL dashboards, and backend integrations for business teams.

Skills
PHP, Laravel, API, SQL, Git, Agile, Scrum, Backend, JavaScript, Reporting

Experience
Backend Developer, Sirati Labs, 2021 - 2025
- Developed Laravel APIs used by 25 internal users across operations and support.
- Improved reporting speed by 35% by optimizing SQL queries and dashboard endpoints.
- Built API integrations that reduced manual data entry by 20%.
- Managed release planning with agile workflows and Git version control.

Education
Bachelor of Computer Science, 2020

Certifications
AWS Certified Cloud Practitioner
CV,
        ];
    }
}
