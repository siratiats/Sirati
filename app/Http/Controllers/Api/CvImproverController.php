<?php

namespace App\Http\Controllers\Api;

use App\Contracts\CvAiProvider;
use App\Enums\AiStatus;
use App\Enums\ResumeClassification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cv\ApplyCvImproverSessionRequest;
use App\Http\Requests\Cv\StoreCvImproverSessionRequest;
use App\Http\Resources\GeneratedCvResource;
use App\Models\CvAnalysis;
use App\Models\User;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use App\Services\CvImprover\CvImproverApplyService;
use App\Services\CvImprover\CvImproverSuggestionService;
use App\Services\CvTextExtractor;
use App\Services\I18n\ServerText;
use App\Services\ResumeClassifier;
use App\Services\Subscriptions\SubscriptionGate;
use App\Support\CvSourceText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CvImproverController extends Controller
{
    public function createSession(
        StoreCvImproverSessionRequest $request,
        CvTextExtractor $extractor,
        AtsScoringService $scorer,
        CvAiProvider $openAi,
        CvImproverSuggestionService $suggestionService,
        SubscriptionGate $gate,
    ): JsonResponse {
        $user = $request->user();
        $validated = $request->validated();
        $languageOverride = isset($validated['language']) && is_string($validated['language'])
            ? $validated['language']
            : null;

        // Path A: Link an existing CvAnalysis owned by the authenticated user.
        if (isset($validated['analysis_id'])) {
            $analysis = CvAnalysis::query()
                ->where('user_id', $user->id)
                ->find($validated['analysis_id']);

            abort_unless($analysis instanceof CvAnalysis, 404);

            return response()->json([
                'data' => $suggestionService->buildSessionPayload($analysis, $user, $languageOverride, cached: true),
            ], 200);
        }

        // Path B: SHA-256 file-hash cache lookup before extraction & quota consumption.
        $fileHash = null;
        $isUploadedPdf = false;
        $hasResumeText = isset($validated['resume_text']) && is_string($validated['resume_text']) && trim($validated['resume_text']) !== '';
        $requestedJobDescription = isset($validated['job_description']) && is_string($validated['job_description']) && trim($validated['job_description']) !== ''
            ? trim($validated['job_description'])
            : null;
        $requestedTargetTitle = isset($validated['target_job_title']) && is_string($validated['target_job_title']) && trim($validated['target_job_title']) !== ''
            ? trim($validated['target_job_title'])
            : null;

        if ($request->hasFile('resume_file')) {
            $file = $request->file('resume_file');
            $realPath = $file->getRealPath();
            $ext = mb_strtolower((string) $file->getClientOriginalExtension());
            $isUploadedPdf = $ext === 'pdf' || mb_strtolower((string) $file->guessExtension()) === 'pdf';

            if (is_string($realPath) && is_file($realPath)) {
                $computedHash = hash_file('sha256', $realPath);
                if (is_string($computedHash) && $computedHash !== '') {
                    $fileHash = $computedHash;

                    if (! $hasResumeText) {
                        $cacheQuery = CvAnalysis::query()
                            ->where('user_id', $user->id)
                            ->where('file_hash', $fileHash)
                            ->where('scorer_version', AtsScoringService::SCORER_VERSION);

                        if ($requestedJobDescription !== null) {
                            $cacheQuery->where('job_description_input', $requestedJobDescription);
                        } else {
                            $cacheQuery->whereNull('job_description_input');
                        }

                        if ($requestedTargetTitle !== null) {
                            $cacheQuery->where('target_job_title', $requestedTargetTitle);
                        }

                        $candidates = $cacheQuery->latest('id')->limit(5)->get();
                        $cachedAnalysis = $candidates->first(function (CvAnalysis $candidate) use ($requestedTargetTitle, $suggestionService, $languageOverride): bool {
                            if ($requestedTargetTitle !== null) {
                                return true;
                            }
                            $lang = $suggestionService->resolveLanguage((string) $candidate->resume_text, $languageOverride);
                            $inferred = $this->inferTargetJobTitle((string) $candidate->resume_text, $lang);

                            return $candidate->target_job_title === $inferred;
                        });

                        if ($cachedAnalysis instanceof CvAnalysis) {
                            return response()->json([
                                'data' => $suggestionService->buildSessionPayload(
                                    $cachedAnalysis,
                                    $user,
                                    $languageOverride,
                                    cached: true,
                                ),
                            ], 200);
                        }
                    }
                }
            }
        }

        // Fast-path quota pre-check before heavy extraction/scoring.
        $gate->assertCanAnalyze($user);

        try {
            $extracted = $extractor->extract($request, allowAiFallback: $gate->allowsFullAnalysis($user));
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $isFileReadError = array_key_exists('resume_file', $errors);

            if ($isUploadedPdf && $isFileReadError) {
                $isAr = ($languageOverride ?? app()->getLocale()) !== 'en';

                return response()->json([
                    'message' => $isAr
                        ? 'تعذّرت قراءة النص من ملف PDF هذا لأنه قد يكون ممسوحاً ضوئياً كصورة. للحصول على أفضل دقة خاصة باللغة العربية، يُنصح برفع السيرة بصيغة DOCX (وورد).'
                        : 'We could not extract readable text from this PDF because it appears scanned or image-based. For the best accuracy—especially with Arabic CVs—please upload a DOCX file instead.',
                    'error_code' => 'SCANNED_OR_UNREADABLE_PDF',
                    'nudge_docx' => true,
                    'errors' => $errors,
                ], 422);
            }

            if ($isFileReadError) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'error_code' => 'UNREADABLE_FILE',
                    'nudge_docx' => false,
                    'errors' => $errors,
                ], 422);
            }

            return response()->json([
                'message' => $e->getMessage(),
                'error_code' => 'TEXT_TOO_SHORT',
                'nudge_docx' => false,
                'errors' => $errors,
            ], 422);
        }

        $classification = (new ResumeClassifier)->classify($extracted['text'], $openAi);
        if ($classification === ResumeClassification::NotResume || $classification === ResumeClassification::Uncertain) {
            return response()->json([
                'message' => ServerText::t('serverAnalysisNotResume'),
                'error_code' => 'NOT_A_RESUME',
                'nudge_docx' => false,
                'errors' => [
                    'resume_text' => [ServerText::t('serverAnalysisNotResume')],
                ],
            ], 422);
        }

        $detectedLanguage = $suggestionService->resolveLanguage($extracted['text'], $languageOverride);
        $targetJobTitle = $validated['target_job_title']
            ?? $this->inferTargetJobTitle($extracted['text'], $detectedLanguage);
        $jobDescription = $validated['job_description'] ?? null;

        $score = $scorer->scoreInput(new ScoreInput(
            resumeText: $extracted['text'],
            targetJobTitle: $targetJobTitle,
            jobDescription: $jobDescription,
        ));

        $prepared = [
            'user_id' => $user->id,
            'target_job_title' => $targetJobTitle,
            'job_description_input' => $jobDescription,
            'original_filename' => $extracted['filename'],
            'file_hash' => $fileHash,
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
            'ai_status' => AiStatus::NotConfigured,
            'ai_feedback' => null,
            'ai_error' => null,
        ];

        $analysis = DB::transaction(function () use ($user, $gate, $prepared): CvAnalysis {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $gate->assertCanAnalyze($lockedUser);

            return CvAnalysis::create($prepared);
        });

        return response()->json([
            'data' => $suggestionService->buildSessionPayload($analysis, $user, $languageOverride, cached: false),
        ], 201);
    }

    public function showSession(
        Request $request,
        CvAnalysis $analysis,
        CvImproverSuggestionService $suggestionService,
        SubscriptionGate $gate,
    ): JsonResponse {
        $gate->isEnforced();
        abort_unless($analysis->user_id === $request->user()->id, 404);

        $languageOverride = $request->query('language');
        $language = is_string($languageOverride) && in_array($languageOverride, ['ar', 'en'], true)
            ? $languageOverride
            : null;

        return response()->json([
            'data' => $suggestionService->buildSessionPayload($analysis, $request->user(), $language, cached: true),
        ], 200);
    }

    public function applySession(
        ApplyCvImproverSessionRequest $request,
        CvAnalysis $analysis,
        CvImproverApplyService $applyService,
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $result = $applyService->apply($request->user(), $analysis, $validated, $request);
        } catch (ValidationException $e) {
            $errorCode = in_array($e->errorBag, ['INVALID_SUGGESTION_KEY', 'FACT_CONFIRMATION_REQUIRED'], true)
                ? $e->errorBag
                : 'VALIDATION_ERROR';

            return response()->json([
                'message' => $e->getMessage(),
                'error_code' => $errorCode,
                'errors' => $e->errors(),
            ], 422);
        }

        $status = ($result['replayed'] ?? false) === true ? 200 : 201;

        return response()->json([
            'data' => [
                'generated_cv' => (new GeneratedCvResource($result['generated_cv']))->toArray($request),
                'analysis_id' => $analysis->id,
                'applied_suggestion_keys' => $result['applied_suggestion_keys'],
                'confirmed_fact_keys' => $result['confirmed_fact_keys'],
                'template' => $result['template'],
                'score_before' => $result['score_before'],
                'score_after' => $result['score_after'],
                'score_delta' => $result['score_delta'],
            ],
        ], $status);
    }

    private function inferTargetJobTitle(string $resumeText, string $language): string
    {
        $lines = array_values(array_filter(array_map(
            // A "Curriculum Vitae" line would shift the name into the job-title position.
            static fn (string $line): string => CvSourceText::withoutDocumentTitle(trim($line)),
            preg_split('/\R/u', $resumeText) ?: [],
        )));

        $headingPattern = '/^(?:summary|professional\s+summary|executive\s+summary|objective|career\s+objective|profile|about\s+me|skills|core\s+skills|technical\s+skills|core\s+competencies|experience|work\s+experience|professional\s+experience|work\s+history|career\s+history|employment\s+history|education|academic\s+background|certifications?|licenses?|projects?|languages?|awards?|courses?|الملخص(?:\s+المهني)?|نبذة(?:\s+عن[ي])?|المهارات(?:\s+الأساسية|\s+التقنية)?|الخبرات(?:\s+العملية|\s+المهنية|\s+الوظيفية)?|الخبرة\s+المهنية|التعليم|المؤهلات(?:\s+العلمية)?|الشهادات(?:\s+والدورات)?|المشاريع|اللغات)\s*:?$/iu';

        $maxIndex = min(count($lines) - 1, 5);
        for ($i = 1; $i <= $maxIndex; $i++) {
            $candidate = trim((string) preg_replace('/^#{1,3}\s+/u', '', $lines[$i]));
            $normalizedDigits = \App\Support\ArabicIndicDigits::normalize($candidate);
            $digitCount = strlen(preg_replace('/\D/', '', $normalizedDigits) ?? '');

            if (
                $candidate !== ''
                && mb_strlen($candidate) >= 3
                && mb_strlen($candidate) <= 80
                && ! str_contains($candidate, '@')
                && ! preg_match('/(?:https?:\/\/|www\.|linkedin\.com|github\.com)/iu', $candidate)
                && $digitCount < 7
                && ! preg_match('/^[-*•●▪]\s+/u', $candidate)
                && ! preg_match($headingPattern, $candidate)
                && AtsScoringService::headingSection($candidate) === null
            ) {
                return $candidate;
            }
        }

        return $language === 'ar' ? 'ملف مهني' : 'General Professional';
    }
}
