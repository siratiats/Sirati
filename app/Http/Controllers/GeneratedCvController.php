<?php

namespace App\Http\Controllers;

use App\Contracts\CvAiProvider;
use App\Cv\CvDocument;
use App\Cv\CvExportGuard;
use App\Cv\CvTextLayout;
use App\Cv\LocalizedText;
use App\Cv\PersonalDetails;
use App\Cv\RegeneratedDocument;
use App\Cv\TemplateSwitch;
use App\Enums\AiStatus;
use App\Http\Requests\Cv\StoreGeneratedCvRequest;
use App\Http\Resources\GeneratedCvResource;
use App\Jobs\GenerateCvContentJob;
use App\Models\CvAnalysis;
use App\Models\CvTemplate;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\Ai\VerifiedCvGenerator;
use App\Services\Ats\CareerPivotDetector;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use App\Services\CvImprover\CvImproverSuggestionService;
use App\Services\CvTemplateRenderer;
use App\Services\EntitlementService;
use App\Services\ErrorReporter;
use App\Services\I18n\ServerText;
use App\Services\Subscriptions\SubscriptionGate;
use App\Support\CvMarkdownIdentityBlock;
use App\Support\CvSourceText;
use App\Support\Idempotency;
use App\Support\SafeAiError;
use App\Support\SignedRecordAccess;
use App\Support\Utf8Sanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

class GeneratedCvController extends Controller
{
    private function subscriptionGate(): SubscriptionGate
    {
        return app(SubscriptionGate::class);
    }

    public function indexApi(Request $request)
    {
        $perPage = min(50, max(1, (int) $request->integer('per_page', 20)));

        return GeneratedCvResource::collection(
            $request->user()->generatedCvs()->latest()->paginate($perPage)
        );
    }

    public function create()
    {
        return view('generated-cvs.create');
    }

    public function store(StoreGeneratedCvRequest $request, CvAiProvider $openAi, AtsScoringService $scorer)
    {
        $isGuest = $request->user() === null;
        $queueAi = ! $isGuest;

        if ($isGuest) {
            $generatedCv = $this->createGeneratedCv(
                $request->validatedPayload(),
                $openAi,
                $scorer,
                null,
                false,
                $request,
                true,
            );
        } else {
            $existing = Idempotency::find($request, GeneratedCv::query());
            if ($existing instanceof GeneratedCv) {
                $generatedCv = $existing;
            } else {
                // Fast-path quota pre-check before computing attributes.
                $this->subscriptionGate()->assertCanGenerateCv($request->user());

                $generatedCv = DB::transaction(function () use ($request, $openAi, $scorer, $queueAi): GeneratedCv {
                    $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

                    $existing = Idempotency::find($request, GeneratedCv::query());
                    if ($existing instanceof GeneratedCv) {
                        return $existing;
                    }

                    // Re-checked under user lock so concurrent free requests cannot double-spend quota.
                    $this->subscriptionGate()->assertCanGenerateCv($user);

                    return $this->createGeneratedCv(
                        $request->validatedPayload(),
                        $openAi,
                        $scorer,
                        $user->id,
                        $queueAi,
                        $request,
                        false,
                    );
                });
            }
        }

        if ($generatedCv->wasRecentlyCreated && $generatedCv->ai_status === AiStatus::Queued) {
            GenerateCvContentJob::dispatch($generatedCv->id);
        }

        return redirect()->to(SignedRecordAccess::temporaryUrl('generated-cvs.show', [
            'generatedCv' => $generatedCv,
        ]));
    }

    public function storeApi(StoreGeneratedCvRequest $request, CvAiProvider $openAi, AtsScoringService $scorer)
    {
        $existing = Idempotency::find($request, GeneratedCv::query());
        if ($existing instanceof GeneratedCv) {
            return new GeneratedCvResource($existing);
        }

        // Fast-path quota pre-check before any sync LLM call.
        $this->subscriptionGate()->assertCanGenerateCv($request->user());

        $queueAi = $request->header('X-Sirati-Async') === '1';
        $attributes = [
            ...$this->generatedCvAttributes($request->validatedPayload(), $openAi, $scorer, $queueAi),
            'user_id' => $request->user()->id,
            'idempotency_key' => Idempotency::key($request),
        ];

        [$generatedCv, $replayed] = DB::transaction(function () use ($request, $attributes): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            $existing = Idempotency::find($request, GeneratedCv::query());
            if ($existing instanceof GeneratedCv) {
                return [$existing, true];
            }

            // Re-checked under user lock so concurrent free requests cannot double-spend quota.
            $this->subscriptionGate()->assertCanGenerateCv($user);

            $generatedCv = Idempotency::firstOrCreate($request, GeneratedCv::query(), fn () => GeneratedCv::create($attributes));
            assert($generatedCv instanceof GeneratedCv);

            return [$generatedCv, ! $generatedCv->wasRecentlyCreated];
        });

        if ($replayed) {
            return new GeneratedCvResource($generatedCv);
        }

        if ($generatedCv->wasRecentlyCreated && $generatedCv->ai_status === AiStatus::Queued) {
            GenerateCvContentJob::dispatch($generatedCv->id, $generatedCv->updated_at?->toISOString());
        }

        // TODO: Remove the synchronous compatibility path only after old app
        // installs that omit X-Sirati-Async have drained from production.

        return (new GeneratedCvResource($generatedCv))
            ->response()
            ->setStatusCode(201);
    }

    public function updateApi(GeneratedCv $generatedCv, StoreGeneratedCvRequest $request, CvAiProvider $openAi, AtsScoringService $scorer)
    {
        $this->authorizeApiAccess($request, $generatedCv);

        $validated = $request->validatedPayload();
        $identityFields = ['full_name', 'email', 'phone', 'linkedin', 'location', 'target_job_title'];
        $contentFields = ['language', 'summary_input', 'skills_input', 'experience_input', 'education_input', 'certifications_input', 'job_description_input', 'languages_input', 'projects_input', 'is_fresh_graduate'];

        $identityChanged = $this->anyFieldChanged($generatedCv, $validated, $identityFields);
        $contentChanged = $this->anyFieldChanged($generatedCv, $validated, $contentFields);

        // Case A: Neither identity nor content changed — skip AI and quota.
        if (! $identityChanged && ! $contentChanged && $this->shouldSkipUnchangedUpdate($generatedCv, $openAi)) {
            return new GeneratedCvResource($generatedCv);
        }

        // Case B: Identity-only change — patch document.personal & re-score without AI or quota.
        if (! $contentChanged && $identityChanged) {
            $this->applyIdentityOnlyUpdate($generatedCv, $validated, $scorer);

            return new GeneratedCvResource($generatedCv->refresh());
        }

        // Case C: Content changed (or unchanged retryable status) — gate with edit quota & preserve prior AI.
        $queueAi = $request->header('X-Sirati-Async') === '1';
        $this->applyContentUpdate($request->user(), $generatedCv, $validated, $openAi, $scorer, $queueAi);

        if ($queueAi && $generatedCv->ai_status === AiStatus::Queued) {
            GenerateCvContentJob::dispatch($generatedCv->id, $generatedCv->updated_at?->toISOString());
        }

        return new GeneratedCvResource($generatedCv->refresh());
    }

    public function cancelApi(Request $request, GeneratedCv $generatedCv)
    {
        $this->authorizeApiAccess($request, $generatedCv);

        $refunded = DB::transaction(function () use ($generatedCv): bool {
            $lockedCv = GeneratedCv::whereKey($generatedCv->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedCv->ai_status, [AiStatus::Queued, AiStatus::Processing], true)) {
                return false;
            }

            $isEditRegeneration = $this->hasPriorEditRegeneration($lockedCv);

            if ($isEditRegeneration) {
                // The document still holds the version before the edit, so the form must match it again;
                // otherwise saving the same edit later looks like "nothing changed".
                $lockedCv->update([
                    ...($lockedCv->edit_backup ?? []),
                    'edit_backup' => null,
                    'ai_status' => AiStatus::Completed,
                    'ai_error' => null,
                ]);
            } else {
                $lockedCv->update([
                    'ai_status' => AiStatus::Cancelled,
                    'ai_error' => null,
                ]);
            }

            return $this->subscriptionGate()->refundQuotaForCv($lockedCv, isEditRegeneration: $isEditRegeneration);
        });

        return response()->json([
            'data' => (new GeneratedCvResource($generatedCv->refresh()))->toArray($request),
            'refunded' => $refunded,
        ]);
    }

    public function retryApi(Request $request, GeneratedCv $generatedCv, CvAiProvider $openAi, AtsScoringService $scorer)
    {
        $this->authorizeApiAccess($request, $generatedCv);

        if (! in_array($generatedCv->ai_status, [AiStatus::Failed, AiStatus::Cancelled, AiStatus::NotConfigured], true)) {
            return new GeneratedCvResource($generatedCv);
        }

        if (! $openAi->isConfigured()) {
            return new GeneratedCvResource($generatedCv);
        }

        $queueAi = $request->header('X-Sirati-Async') === '1';

        [$lockedCv, $shouldRun] = DB::transaction(function () use ($request, $generatedCv): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $lockedCv = GeneratedCv::whereKey($generatedCv->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedCv->ai_status, [AiStatus::Failed, AiStatus::Cancelled, AiStatus::NotConfigured], true)) {
                return [$lockedCv, false];
            }

            if ($lockedCv->ai_status === AiStatus::Cancelled) {
                $hasPriorAi = $this->hasPriorEditRegeneration($lockedCv);
                if ($hasPriorAi) {
                    $this->subscriptionGate()->assertCanRegenerateCv($user);
                    $this->subscriptionGate()->recordEditRegeneration($user, $lockedCv);
                } else {
                    $this->subscriptionGate()->assertCanGenerateCv($user);
                    $this->subscriptionGate()->recordCvCreation($user, $lockedCv);
                }
            }

            $lockedCv->update([
                'ai_status' => AiStatus::Queued,
                'ai_error' => null,
            ]);

            return [$lockedCv, true];
        });

        if (! $shouldRun) {
            return new GeneratedCvResource($lockedCv->refresh());
        }

        if ($queueAi) {
            GenerateCvContentJob::dispatch($lockedCv->id, $lockedCv->updated_at?->toISOString());

            return new GeneratedCvResource($lockedCv->refresh());
        }

        $this->executeSyncRetry($lockedCv, $openAi, $scorer);

        return new GeneratedCvResource($lockedCv->refresh());
    }

    public function destroyApi(GeneratedCv $generatedCv)
    {
        $this->authorizeApiAccess(request(), $generatedCv);

        $generatedCv->delete();

        return response()->json(['message' => ServerText::t('serverCvDeleted')]);
    }

    public function duplicateApi(GeneratedCv $generatedCv, Request $request)
    {
        $this->authorizeApiAccess($request, $generatedCv);

        $copy = DB::transaction(function () use ($generatedCv, $request): GeneratedCv {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->subscriptionGate()->assertCanGenerateCv($user);

            return $generatedCv->duplicateForUser($user->id);
        });

        return (new GeneratedCvResource($copy))
            ->response()
            ->setStatusCode(201);
    }

    public function previewTemplateSwitch(
        GeneratedCv $generatedCv,
        Request $request,
        CvTemplateRenderer $renderer,
    ) {
        $this->authorizeApiAccess($request, $generatedCv);

        $validated = $request->validate([
            'template' => ['required', 'string', 'max:120'],
        ]);

        $language = $generatedCv->language === 'en' ? 'en' : 'ar';
        $template = $renderer->resolve($validated['template'], $language);
        $result = (new TemplateSwitch)->evaluate($generatedCv->cvDocument(), $template);

        return response()->json(['data' => $result->toArray($language)]);
    }

    public function storeFromAnalysisApi(CvAnalysis $analysis, Request $request, CvAiProvider $openAi, AtsScoringService $scorer)
    {
        $this->subscriptionGate()->isEnforced();
        abort_unless($analysis->user_id === $request->user()->id, 404);

        $overrides = $request->validate([
            'full_name' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'linkedin' => ['nullable', 'string', 'max:255', 'not_regex:/^\s*(javascript|data|vbscript|file):/i'],
            'location' => ['nullable', 'string', 'max:160'],
            'language' => ['nullable', 'in:ar,en'],
            'gap_answers' => ['nullable', 'array'],
            'gap_answers.linkedin' => ['nullable', 'string', 'max:255', 'not_regex:/^\s*(javascript|data|vbscript|file):/i'],
            'gap_answers.experience_dates' => ['nullable', 'string', 'max:120'],
            'gap_answers.metric_answers' => ['nullable', 'array', 'max:5'],
            'gap_answers.metric_answers.*.id' => ['required_with:gap_answers.metric_answers', 'string', 'max:64'],
            'gap_answers.metric_answers.*.original_bullet' => ['nullable', 'string', 'max:400'],
            'gap_answers.metric_answers.*.metric' => ['required_with:gap_answers.metric_answers', 'string', 'max:200'],
            'gap_answers.confirmed_keywords' => ['nullable', 'array', 'max:15'],
            'gap_answers.confirmed_keywords.*' => ['string', 'max:80'],
            'gap_answers.transferable_skills' => ['nullable', 'array', 'max:10'],
            'gap_answers.transferable_skills.*' => ['string', 'max:80'],
            'gap_answers.career_pivot_confirmed' => ['nullable', 'boolean'],
            'gap_answers.target_job_title' => ['nullable', 'string', 'max:160'],
            'gap_answers.job_description' => ['nullable', 'string', 'max:4000'],
        ]);

        $existing = Idempotency::find($request, GeneratedCv::query());
        if ($existing instanceof GeneratedCv) {
            return new GeneratedCvResource($existing);
        }

        $this->subscriptionGate()->assertCanGenerateCv($request->user());

        $queueAi = $request->header('X-Sirati-Async') === '1';
        $attributes = [
            ...$this->generatedCvAttributes(
                $this->payloadFromAnalysis($analysis, $overrides, (string) $request->user()->name),
                $openAi,
                $scorer,
                $queueAi,
            ),
            'user_id' => $request->user()->id,
            'source_analysis_id' => $analysis->id,
            'idempotency_key' => Idempotency::key($request),
        ];

        [$generatedCv, $replayed] = DB::transaction(function () use ($request, $attributes): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            $existing = Idempotency::find($request, GeneratedCv::query());
            if ($existing instanceof GeneratedCv) {
                return [$existing, true];
            }

            $this->subscriptionGate()->assertCanGenerateCv($user);

            $generatedCv = Idempotency::firstOrCreate($request, GeneratedCv::query(), fn () => GeneratedCv::create($attributes));
            assert($generatedCv instanceof GeneratedCv);

            return [$generatedCv, ! $generatedCv->wasRecentlyCreated];
        });

        if ($replayed) {
            return new GeneratedCvResource($generatedCv);
        }

        if ($generatedCv->wasRecentlyCreated && $generatedCv->ai_status === AiStatus::Queued) {
            GenerateCvContentJob::dispatch($generatedCv->id, $generatedCv->updated_at?->toISOString());
        }

        return (new GeneratedCvResource($generatedCv))
            ->response()
            ->setStatusCode(201);
    }

    public function enhanceJobDescription(Request $request, CvAiProvider $openAi)
    {
        $this->subscriptionGate()->assertCanEnhance($request->user());

        $validated = $request->validate([
            'target_job_title' => ['required', 'string', 'max:160'],
            'job_description' => ['nullable', 'string', 'max:4000'],
            'language' => ['required', 'in:ar,en'],
        ]);

        $aiStatus = AiStatus::NotConfigured;
        $aiError = null;
        $trimmedDescription = trim((string) ($validated['job_description'] ?? ''));
        $result = [
            'enhanced_description' => $trimmedDescription,
            'suggested_keywords' => [$validated['target_job_title']],
            'responsibilities' => [],
            'requirements' => [],
        ];

        if ($openAi->isConfigured()) {
            $startedAt = hrtime(true);

            try {
                $aiResult = call_user_func(
                    [$openAi, 'enhanceJobDescription'],
                    $validated['target_job_title'],
                    $validated['job_description'] ?? null,
                    $validated['language'],
                );

                $result = [
                    'enhanced_description' => (string) ($aiResult['enhanced_description'] ?? $trimmedDescription),
                    'suggested_keywords' => array_values(array_filter(array_map('strval', $aiResult['suggested_keywords'] ?? [$validated['target_job_title']]))),
                    'responsibilities' => array_values(array_filter(array_map('strval', $aiResult['responsibilities'] ?? []))),
                    'requirements' => array_values(array_filter(array_map('strval', $aiResult['requirements'] ?? []))),
                ];
                $aiStatus = AiStatus::Completed;
            } catch (Throwable $exception) {
                $aiStatus = AiStatus::Failed;
                $aiError = SafeAiError::sanitize($exception->getMessage(), $validated['language']);
                $this->reportAiFailure($exception, 'enhance_job_description', $startedAt, $request->user()?->id);
            }
        } else {
            $aiError = ServerText::t('serverCvEnhanceUnavailable', [], $validated['language']);
        }

        return response()->json([
            'data' => [
                ...$result,
                'ai_status' => $aiStatus->value,
                'ai_error' => $aiError,
            ],
        ]);
    }

    public function enhanceField(Request $request, CvAiProvider $openAi)
    {
        $this->subscriptionGate()->assertCanEnhance($request->user());

        $validated = $request->validate([
            'field' => ['required', 'in:summary,skills,experience,education,certifications'],
            'draft' => ['required', 'string', 'min:10', 'max:12000'],
            'job_title' => ['required', 'string', 'max:160'],
            'language' => ['required', 'in:ar,en'],
            'context' => ['nullable', 'string', 'max:4000'],
        ]);

        if (! $openAi->isConfigured()) {
            $unavailable = ServerText::t('serverCvEnhanceUnavailable', [], $validated['language']);

            return response()->json([
                'data' => [
                    'enhanced_text' => $validated['draft'],
                    'changes_made' => [],
                    'missing_facts' => [$unavailable],
                    'ats_keywords_added' => [],
                    'unverified_claims' => [],
                    'ai_status' => AiStatus::NotConfigured->value,
                    'ai_error' => $unavailable,
                ],
            ]);
        }

        $startedAt = hrtime(true);
        $draftInput = $validated['draft'];
        $context = trim((string) ($validated['context'] ?? ''));
        if ($validated['field'] === 'summary' && $context !== '') {
            $draftInput = trim($draftInput)."\n\nSupported context facts:\n".$context;
        }

        try {
            $result = $openAi->enhanceCvField(
                $validated['field'],
                $draftInput,
                $validated['job_title'],
                $validated['language'],
            );

            return response()->json([
                'data' => [
                    ...$result,
                    'ai_status' => AiStatus::Completed->value,
                    'ai_error' => null,
                ],
            ]);
        } catch (Throwable $exception) {
            $this->reportAiFailure($exception, 'enhance_field', $startedAt, $request->user()?->id);
            $safeError = SafeAiError::sanitize($exception->getMessage(), $validated['language']);

            return response()->json([
                'data' => [
                    'enhanced_text' => $validated['draft'],
                    'changes_made' => [],
                    'missing_facts' => [
                        ServerText::t('serverCvEnhanceFailed', [], $validated['language']),
                    ],
                    'ats_keywords_added' => [],
                    'unverified_claims' => [],
                    'ai_status' => AiStatus::Failed->value,
                    'ai_error' => $safeError,
                ],
            ]);
        }
    }

    public function show(Request $request, GeneratedCv $generatedCv)
    {
        SignedRecordAccess::authorize($request, $generatedCv);

        $pdfUrl = SignedRecordAccess::temporaryUrl('generated-cvs.pdf', [
            'generatedCv' => $generatedCv,
        ]);

        return view('generated-cvs.show', compact('generatedCv', 'pdfUrl'));
    }

    public function showApi(Request $request, GeneratedCv $generatedCv)
    {
        $this->authorizeApiAccess($request, $generatedCv);

        return new GeneratedCvResource($generatedCv);
    }

    public function downloadPdf(Request $request, GeneratedCv $generatedCv, CvTemplateRenderer $renderer)
    {
        SignedRecordAccess::authorize($request, $generatedCv);

        $user = $request->user() ?? $generatedCv->user;

        // This signed link opens in a browser: say what is missing in words,
        // not with a bare error page.
        $blocked = CvExportGuard::blockedReason($generatedCv);
        if ($blocked !== null) {
            return response()->view('generated-cvs.not-ready', [
                'messageAr' => CvExportGuard::message($blocked, 'ar'),
                'messageEn' => CvExportGuard::message($blocked, 'en'),
            ], $blocked === CvExportGuard::BLOCKED_GENERATING ? 409 : 422);
        }

        CvExportGuard::assertExportable($generatedCv, $user);

        $rawTemplate = $request->query('template');
        $rawLanguage = $request->query('language');

        return $renderer->downloadResponse(
            $generatedCv,
            is_string($rawTemplate) ? $rawTemplate : null,
            $user,
            is_string($rawLanguage) ? $rawLanguage : null,
        );
    }

    public function downloadPdfApi(Request $request, GeneratedCv $generatedCv, CvTemplateRenderer $renderer)
    {
        $this->authorizeApiAccess($request, $generatedCv);
        CvExportGuard::assertExportable($generatedCv, $request->user());

        $rawTemplate = $request->query('template');
        $rawLanguage = $request->query('language');

        return $renderer->downloadResponse(
            $generatedCv,
            is_string($rawTemplate) ? $rawTemplate : null,
            $request->user(),
            is_string($rawLanguage) ? $rawLanguage : null,
        );
    }

    public function previewHtmlApi(
        Request $request,
        GeneratedCv $generatedCv,
        CvTemplateRenderer $renderer,
        EntitlementService $entitlements,
    ) {
        $this->authorizeApiAccess($request, $generatedCv);

        $rawTemplate = $request->query('template');
        $templateKey = is_string($rawTemplate) ? $rawTemplate : null;
        $rawLanguage = $request->query('language', $generatedCv->language);
        $language = is_string($rawLanguage) ? $rawLanguage : $generatedCv->language;
        if ($language !== 'en' && $language !== 'ar') {
            $language = $generatedCv->language === 'en' ? 'en' : 'ar';
        }

        if ($templateKey !== null && trim($templateKey) !== '') {
            $requestedTemplate = CvTemplate::query()
                ->where(function ($query) use ($templateKey): void {
                    $query->where('slug', $templateKey);
                    if (ctype_digit($templateKey)) {
                        $query->orWhere('id', (int) $templateKey);
                    }
                })
                ->first();

            if ($requestedTemplate !== null && ! $entitlements->canPreviewTemplate($request->user(), $requestedTemplate)) {
                abort(404, ServerText::t('serverCvTemplateUnavailable'));
            }
        }

        $template = $renderer->resolve($templateKey, $language);
        $shouldWatermark = $entitlements->shouldWatermark($request->user(), $template);

        $html = $renderer->renderHtml($generatedCv, $templateKey, $shouldWatermark, $language);

        $gate = $this->subscriptionGate();

        return response()->json([
            'data' => [
                'html' => $html,
                'is_premium' => $template->isPremium(),
                'is_watermarked' => $shouldWatermark,
                'can_download' => $gate->allowsDownload($request->user()),
                'access' => $gate->stateFor($request->user()),
                'template' => [
                    'id' => $template->id,
                    'slug' => $template->slug,
                    'name' => $template->displayName($language),
                ],
            ],
        ]);
    }

    private function createGeneratedCv(
        array $validated,
        CvAiProvider $openAi,
        AtsScoringService $scorer,
        ?int $userId = null,
        bool $queueAi = false,
        ?Request $request = null,
        bool $skipAi = false,
    ): GeneratedCv {
        $create = function () use ($validated, $openAi, $scorer, $queueAi, $userId, $request, $skipAi) {
            return GeneratedCv::create([
                ...$this->generatedCvAttributes($validated, $openAi, $scorer, $queueAi, $skipAi),
                'user_id' => $userId,
                'idempotency_key' => $request ? Idempotency::key($request) : null,
            ]);
        };

        if ($request === null) {
            return $create();
        }

        $generatedCv = Idempotency::firstOrCreate($request, GeneratedCv::query(), $create);
        assert($generatedCv instanceof GeneratedCv);

        return $generatedCv;
    }

    private function anyFieldChanged(GeneratedCv $generatedCv, array $validated, array $fields): bool
    {
        $formPayload = is_array($generatedCv->form_payload) ? $generatedCv->form_payload : [];

        foreach ($fields as $field) {
            $existingRaw = $generatedCv->getAttribute($field) ?? ($formPayload[$field] ?? null);
            $incoming = $this->normalizeFieldForComparison($field, $validated[$field] ?? null);
            $existing = $this->normalizeFieldForComparison($field, $existingRaw);

            if ($incoming !== $existing) {
                return true;
            }
        }

        return false;
    }

    private function normalizeFieldForComparison(string $field, mixed $value): string
    {
        if ($field === 'is_fresh_graduate') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }

        $text = Utf8Sanitizer::sanitize((string) ($value ?? ''));
        if ($field === 'summary_input') {
            $text = CvTextLayout::unwrapText($text);
        }

        return trim($text);
    }

    private function shouldSkipUnchangedUpdate(GeneratedCv $generatedCv, CvAiProvider $openAi): bool
    {
        return in_array($generatedCv->ai_status, [AiStatus::Completed, AiStatus::Queued, AiStatus::Processing], true)
            || ($generatedCv->ai_status === AiStatus::NotConfigured && ! $openAi->isConfigured());
    }

    private function hasPriorEditRegeneration(GeneratedCv $generatedCv): bool
    {
        if (trim((string) $generatedCv->generated_markdown) === '') {
            return false;
        }

        if ($generatedCv->ai_output !== null) {
            return true;
        }

        if ($generatedCv->user_id === null) {
            return false;
        }

        return DB::table('cv_edit_regenerations')
            ->where('user_id', $generatedCv->user_id)
            ->where('generated_cv_id', $generatedCv->id)
            ->whereNull('refunded_at')
            ->exists();
    }

    private function hasPriorCompletedAi(GeneratedCv $generatedCv): bool
    {
        return ($generatedCv->ai_output !== null || $generatedCv->ai_status === AiStatus::Completed)
            && trim((string) $generatedCv->generated_markdown) !== '';
    }

    private function applyIdentityOnlyUpdate(GeneratedCv $generatedCv, array $validated, AtsScoringService $scorer): void
    {
        $language = ($generatedCv->language ?? 'ar') === 'en' ? 'en' : 'ar';
        $personal = new PersonalDetails(
            fullName: LocalizedText::forLanguage($language, (string) $validated['full_name']),
            headline: LocalizedText::forLanguage($language, (string) $validated['target_job_title']),
            email: $this->filledValue($validated['email'] ?? null),
            phone: $this->filledValue($validated['phone'] ?? null),
            linkedin: $this->filledValue($validated['linkedin'] ?? null),
            location: LocalizedText::forLanguage($language, (string) ($validated['location'] ?? '')),
        );
        $document = $generatedCv->cvDocument()->withPersonalDetails($personal, $language);

        $bodyMarkdown = trim((string) $generatedCv->generated_markdown) !== ''
            ? (string) $generatedCv->generated_markdown
            : $this->localTemplate($validated);

        $score = $this->scoreMarkdownWithIdentity($bodyMarkdown, [
            ...$validated,
            'job_description_input' => $generatedCv->job_description_input,
        ], $scorer);

        $formPayloadWithoutDoc = $validated;
        unset($formPayloadWithoutDoc['document']);
        $existingFormPayload = is_array($generatedCv->form_payload) && $generatedCv->form_payload !== []
            ? array_merge($generatedCv->form_payload, [
                'full_name' => $validated['full_name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'linkedin' => $validated['linkedin'],
                'location' => $validated['location'],
                'target_job_title' => $validated['target_job_title'],
            ])
            : $formPayloadWithoutDoc;

        // An earlier edit may still be waiting: cancelling it must not undo this one.
        $identity = array_intersect_key($validated, array_flip(['full_name', 'email', 'phone', 'linkedin', 'location', 'target_job_title']));
        $editBackup = $generatedCv->edit_backup;
        if ($editBackup !== null) {
            $editBackup = [...$editBackup, ...$identity, 'form_payload' => [...($editBackup['form_payload'] ?? []), ...$identity]];
        }

        $generatedCv->update([
            'full_name' => $validated['full_name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'],
            'linkedin' => $validated['linkedin'],
            'location' => $validated['location'],
            'target_job_title' => $validated['target_job_title'],
            'form_payload' => $existingFormPayload,
            'edit_backup' => $editBackup,
            'document' => $document->toArray(),
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
            'criteria' => $score['criteria'],
        ]);
    }

    private function applyContentUpdate(
        User $requestUser,
        GeneratedCv $generatedCv,
        array $validated,
        CvAiProvider $openAi,
        AtsScoringService $scorer,
        bool $queueAi,
    ): void {
        $documentInput = $validated['document'] ?? null;
        $formPayload = $validated;
        unset($formPayload['document']);

        $modelAttributes = $formPayload;
        unset(
            $modelAttributes['mode'],
            $modelAttributes['enhancement_context'],
            $modelAttributes['is_fresh_graduate'],
            $modelAttributes['languages_input'],
            $modelAttributes['projects_input'],
        );

        if ($queueAi && $openAi->isConfigured()) {
            DB::transaction(function () use ($requestUser, $generatedCv, $modelAttributes, $formPayload, $documentInput, $scorer): void {
                $user = User::whereKey($requestUser->id)->lockForUpdate()->firstOrFail();
                $this->subscriptionGate()->assertCanRegenerateCv($user);

                $lockedCv = GeneratedCv::whereKey($generatedCv->id)->lockForUpdate()->firstOrFail();
                $hasPriorAi = $this->hasPriorCompletedAi($lockedCv);

                if ($hasPriorAi) {
                    $lockedCv->update([
                        ...$modelAttributes,
                        'edit_backup' => $lockedCv->backupBeforeEdit(),
                        'form_payload' => $formPayload,
                        'ai_status' => AiStatus::Queued,
                        'ai_error' => null,
                    ]);
                } else {
                    $markdown = $this->stripIdentityFromMarkdown($this->localTemplate($formPayload), $formPayload);
                    $score = $this->scoreMarkdownWithIdentity($markdown, $formPayload, $scorer);
                    $document = is_array($documentInput)
                        ? CvDocument::fromArray($documentInput)->withExportLanguage($formPayload['language'])
                        : CvDocument::fromLegacy($formPayload);

                    $lockedCv->update([
                        ...$modelAttributes,
                        'generated_markdown' => $markdown,
                        'form_payload' => $formPayload,
                        'document' => $document->toArray(),
                        'ai_status' => AiStatus::Queued,
                        'ai_output' => null,
                        'ai_error' => null,
                        'score_total' => $score['total'],
                        'grade' => $score['grade'],
                        'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
                        'criteria' => $score['criteria'],
                    ]);
                }

                $this->subscriptionGate()->recordEditRegeneration($user, $lockedCv);
            });

            $generatedCv->refresh();

            return;
        }

        // Synchronous edit regeneration or AI unconfigured.
        $this->subscriptionGate()->assertCanRegenerateCv($requestUser);
        $aiResult = $openAi->isConfigured()
            ? $this->invokeSyncAi($formPayload, $openAi, $requestUser->id)
            : ['status' => AiStatus::NotConfigured, 'output' => null, 'markdown' => null, 'error' => null];

        DB::transaction(function () use (
            $requestUser,
            $generatedCv,
            $modelAttributes,
            $formPayload,
            $documentInput,
            $aiResult,
            $scorer,
        ): void {
            $user = User::whereKey($requestUser->id)->lockForUpdate()->firstOrFail();
            $this->subscriptionGate()->assertCanRegenerateCv($user);

            $lockedCv = GeneratedCv::whereKey($generatedCv->id)->lockForUpdate()->firstOrFail();
            $hasPriorAi = $this->hasPriorCompletedAi($lockedCv);

            if ($aiResult['status'] === AiStatus::Completed) {
                $rawAiMarkdown = trim((string) ($aiResult['markdown'] ?? '')) !== ''
                    ? (string) $aiResult['markdown']
                    : $this->localTemplate($formPayload);
                $markdown = $this->stripIdentityFromMarkdown($rawAiMarkdown, $formPayload);
                if (trim($markdown) === '') {
                    $markdown = $this->stripIdentityFromMarkdown($this->localTemplate($formPayload), $formPayload);
                }
                $score = $this->scoreMarkdownWithIdentity($markdown, $formPayload, $scorer);
                $language = ($formPayload['language'] ?? 'ar') === 'en' ? 'en' : 'ar';
                $baseDocument = is_array($documentInput)
                    ? CvDocument::fromArray($documentInput)->withExportLanguage($language)
                    : CvDocument::fromLegacy($formPayload);
                $document = trim($markdown) !== ''
                    ? $baseDocument->overlayGeneratedMarkdown(
                        $markdown,
                        $language,
                        isset($aiResult['output']['headline']) ? (string) $aiResult['output']['headline'] : null,
                        $formPayload,
                    )
                    : $baseDocument;
                // A document sent by the client already says what to keep.
                if (! is_array($documentInput) && is_array($lockedCv->document) && $lockedCv->document !== []) {
                    $document = RegeneratedDocument::keepExisting($document, $lockedCv->cvDocument(), $language);
                }

                $lockedCv->update([
                    ...$modelAttributes,
                    'generated_markdown' => $markdown,
                    'form_payload' => $formPayload,
                    'document' => $document->toArray(),
                    'edit_backup' => null,
                    'ai_status' => AiStatus::Completed,
                    'ai_output' => $aiResult['output'],
                    'ai_error' => null,
                    'score_total' => $score['total'],
                    'grade' => $score['grade'],
                    'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
                    'criteria' => $score['criteria'],
                ]);
            } elseif ($hasPriorAi) {
                // Preserve prior completed AI markdown, document, and ai_output when edit-regeneration fails.
                $lockedCv->update([
                    ...$modelAttributes,
                    'edit_backup' => $lockedCv->backupBeforeEdit(),
                    'form_payload' => $formPayload,
                    'ai_status' => $aiResult['status'],
                    'ai_error' => $aiResult['error'],
                ]);
            } else {
                $markdown = $this->stripIdentityFromMarkdown($this->localTemplate($formPayload), $formPayload);
                $score = $this->scoreMarkdownWithIdentity($markdown, $formPayload, $scorer);
                $document = is_array($documentInput)
                    ? CvDocument::fromArray($documentInput)->withExportLanguage($formPayload['language'])
                    : CvDocument::fromLegacy($formPayload);

                $lockedCv->update([
                    ...$modelAttributes,
                    'generated_markdown' => $markdown,
                    'form_payload' => $formPayload,
                    'document' => $document->toArray(),
                    'ai_status' => $aiResult['status'],
                    'ai_output' => null,
                    'ai_error' => $aiResult['error'],
                    'score_total' => $score['total'],
                    'grade' => $score['grade'],
                    'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
                    'criteria' => $score['criteria'],
                ]);
            }

            $this->subscriptionGate()->recordEditRegeneration($user, $lockedCv);
        });

        $generatedCv->refresh();
    }

    private function executeSyncRetry(GeneratedCv $generatedCv, CvAiProvider $openAi, AtsScoringService $scorer): void
    {
        $payload = is_array($generatedCv->form_payload) && $generatedCv->form_payload !== []
            ? $generatedCv->form_payload
            : [
                'full_name' => $generatedCv->full_name,
                'email' => $generatedCv->email,
                'phone' => $generatedCv->phone,
                'linkedin' => $generatedCv->linkedin,
                'location' => $generatedCv->location,
                'target_job_title' => $generatedCv->target_job_title,
                'job_description_input' => $generatedCv->job_description_input,
                'language' => $generatedCv->language ?? 'ar',
                'summary_input' => $generatedCv->summary_input,
                'skills_input' => $generatedCv->skills_input,
                'experience_input' => $generatedCv->experience_input,
                'education_input' => $generatedCv->education_input,
                'certifications_input' => $generatedCv->certifications_input,
            ];

        $aiResult = $this->invokeSyncAi($payload, $openAi, $generatedCv->user_id, requireMarkdown: true);

        if ($aiResult['status'] !== AiStatus::Completed) {
            $generatedCv->update([
                'ai_status' => AiStatus::Failed,
                'ai_error' => $aiResult['error'],
            ]);

            return;
        }

        $markdown = $this->stripIdentityFromMarkdown((string) $aiResult['markdown'], $payload);
        $score = $this->scoreMarkdownWithIdentity($markdown, $payload, $scorer);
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
            isset($aiResult['output']['headline']) ? (string) $aiResult['output']['headline'] : null,
            $generatedCv->form_payload,
        );
        if (is_array($generatedCv->document) && $generatedCv->document !== []) {
            $document = RegeneratedDocument::keepExisting($document, $generatedCv->cvDocument(), $language);
        }

        $generatedCv->update([
            'generated_markdown' => $markdown,
            'document' => $document->toArray(),
            'edit_backup' => null,
            'ai_status' => AiStatus::Completed,
            'ai_output' => $aiResult['output'],
            'ai_error' => null,
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
            'criteria' => $score['criteria'],
        ]);
    }

    /**
     * @return array{status: AiStatus, output: ?array, markdown: ?string, error: ?string}
     */
    private function invokeSyncAi(array $payload, CvAiProvider $openAi, ?int $userId = null, bool $requireMarkdown = false): array
    {
        $startedAt = hrtime(true);
        $isEnhanceFromAnalysis = ($payload['mode'] ?? null) === 'enhance_from_analysis';

        try {
            // generate_cv gets no second long AI call inside a request; unsupported numbers are removed instead.
            $aiOutput = (new VerifiedCvGenerator)->generate($openAi, $payload, retry: $isEnhanceFromAnalysis) ?? [];

            $markdown = $aiOutput['cv_markdown'] ?? null;
            if ($requireMarkdown && trim((string) $markdown) === '') {
                throw new UnexpectedValueException('AI provider returned no cv_markdown.');
            }

            return [
                'status' => AiStatus::Completed,
                'output' => $aiOutput,
                'markdown' => is_string($markdown) ? $markdown : null,
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $this->reportAiFailure(
                $exception,
                $isEnhanceFromAnalysis ? 'enhance_from_analysis' : 'generate_cv',
                $startedAt,
                $userId,
            );

            return [
                'status' => AiStatus::Failed,
                'output' => null,
                'markdown' => null,
                'error' => $exception->getMessage(),
            ];
        }
    }

    private function stripIdentityFromMarkdown(string $markdown, array $payload): string
    {
        return CvMarkdownIdentityBlock::strip(
            $markdown,
            (string) ($payload['full_name'] ?? ''),
            (string) ($payload['target_job_title'] ?? ''),
            [
                (string) ($payload['email'] ?? ''),
                (string) ($payload['phone'] ?? ''),
                (string) ($payload['linkedin'] ?? ''),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function scoreMarkdownWithIdentity(string $markdown, array $payload, AtsScoringService $scorer): array
    {
        return $scorer->scoreInput(ScoreInput::fromMarkdownWithIdentity(
            bodyMarkdown: $markdown,
            targetJobTitle: (string) ($payload['target_job_title'] ?? ''),
            fullName: (string) ($payload['full_name'] ?? ''),
            email: isset($payload['email']) ? (string) $payload['email'] : null,
            phone: isset($payload['phone']) ? (string) $payload['phone'] : null,
            linkedin: isset($payload['linkedin']) ? (string) $payload['linkedin'] : null,
            location: isset($payload['location']) ? (string) $payload['location'] : null,
            jobDescription: isset($payload['job_description_input']) ? (string) $payload['job_description_input'] : null,
        ));
    }

    private function authorizeApiAccess(Request $request, GeneratedCv $generatedCv): void
    {
        abort_unless($generatedCv->user_id === $request->user()->id, 404);
    }

    private function generatedCvAttributes(
        array $validated,
        CvAiProvider $openAi,
        AtsScoringService $scorer,
        bool $queueAi = false,
        bool $skipAi = false,
    ): array {
        $documentInput = $validated['document'] ?? null;
        unset($validated['document']);

        $aiStatus = AiStatus::NotConfigured;
        $aiOutput = null;
        $aiError = null;
        $markdown = $this->localTemplate($validated);

        if (! $skipAi && $openAi->isConfigured()) {
            if ($queueAi) {
                $aiStatus = AiStatus::Queued;
            } else {
                $aiResult = $this->invokeSyncAi($validated, $openAi);
                $aiStatus = $aiResult['status'];
                $aiOutput = $aiResult['output'];
                $aiError = $aiResult['error'];
                if ($aiStatus === AiStatus::Completed && trim((string) ($aiResult['markdown'] ?? '')) !== '') {
                    $markdown = (string) $aiResult['markdown'];
                }
            }
        }

        $markdown = $this->stripIdentityFromMarkdown($markdown, $validated);
        if (trim($markdown) === '') {
            $markdown = $this->stripIdentityFromMarkdown($this->localTemplate($validated), $validated);
        }
        $score = $this->scoreMarkdownWithIdentity($markdown, $validated, $scorer);

        $document = is_array($documentInput)
            ? CvDocument::fromArray($documentInput)->withExportLanguage($validated['language'])
            : CvDocument::fromLegacy($validated);

        if ($aiStatus === AiStatus::Completed && trim($markdown) !== '') {
            $language = ($validated['language'] ?? 'ar') === 'en' ? 'en' : 'ar';
            $document = $document->overlayGeneratedMarkdown(
                $markdown,
                $language,
                isset($aiOutput['headline']) ? (string) $aiOutput['headline'] : null,
                $validated,
            );
        }

        $modelAttributes = $validated;
        unset(
            $modelAttributes['mode'],
            $modelAttributes['enhancement_context'],
            $modelAttributes['is_fresh_graduate'],
            $modelAttributes['languages_input'],
            $modelAttributes['projects_input'],
        );

        return [
            ...$modelAttributes,
            'generated_markdown' => $markdown,
            'form_payload' => $validated,
            'document' => $document->toArray(),
            'ai_status' => $aiStatus,
            'ai_output' => $aiOutput,
            'ai_error' => $aiError,
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
            'criteria' => $score['criteria'],
        ];
    }

    private function payloadFromAnalysis(CvAnalysis $analysis, array $overrides, string $accountName = ''): array
    {
        $resumeText = $analysis->resume_text;
        $gapAnswers = is_array($overrides['gap_answers'] ?? null) ? $overrides['gap_answers'] : [];

        $confirmedKeywords = array_values(array_filter(array_map(
            static fn (mixed $kw): string => is_scalar($kw) ? trim((string) $kw) : '',
            is_array($gapAnswers['confirmed_keywords'] ?? null) ? $gapAnswers['confirmed_keywords'] : [],
        )));
        $transferableSkills = array_values(array_filter(array_map(
            static fn (mixed $kw): string => is_scalar($kw) ? trim((string) $kw) : '',
            is_array($gapAnswers['transferable_skills'] ?? null) ? $gapAnswers['transferable_skills'] : [],
        )));

        $skills = array_values(array_unique(array_filter([
            ...($analysis->keywords_found ?? []),
            ...$confirmedKeywords,
            ...$transferableSkills,
        ])));

        $targetJobTitle = $this->filledValue($gapAnswers['target_job_title'] ?? null)
            ?? $analysis->target_job_title;

        $careerPivot = CareerPivotDetector::detect($resumeText, $targetJobTitle);

        $jobDescription = $this->filledValue($gapAnswers['job_description'] ?? null)
            ?? $this->filledValue($analysis->job_description_input);

        $linkedin = $this->filledValue($overrides['linkedin'] ?? null)
            ?? $this->filledValue($gapAnswers['linkedin'] ?? null)
            ?? $this->firstMatch('/linkedin\.com\/in\/[^\s|]+/iu', $resumeText);

        $educationBlock = $this->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:education|academic\s+background|التعليم|المؤهلات(?:\s+العلمية)?)\s*:?$/iu',
        );
        $certificationsBlock = $this->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:certifications?|licenses?(?:\s*&\s*certifications?)?|الشهادات(?:\s+والدورات)?|الدورات\s+والشهادات)\s*:?$/iu',
        );

        $language = $this->filledValue($overrides['language'] ?? null) ?? $this->detectLanguage($resumeText);

        return [
            'mode' => 'enhance_from_analysis',
            'full_name' => $this->filledValue($overrides['full_name'] ?? null)
                ?? $this->guessFullName($resumeText, $accountName),
            'email' => $this->filledValue($overrides['email'] ?? null)
                ?? $this->firstMatch('/[\w.+-]+@(?:[\w-]+\.)+[a-z]{2,}/iu', $resumeText),
            'phone' => $this->filledValue($overrides['phone'] ?? null)
                ?? $this->extractPhone($resumeText),
            'linkedin' => $linkedin,
            'location' => $this->filledValue($overrides['location'] ?? null),
            'target_job_title' => $targetJobTitle,
            'job_description_input' => $jobDescription,
            'language' => $language,
            'summary_input' => data_get($analysis->ai_feedback, 'rewritten_summary'),
            'skills_input' => $skills ? implode(', ', $skills) : $targetJobTitle,
            'experience_input' => $this->analysisExperienceInput($analysis),
            'education_input' => $educationBlock ?? '',
            'certifications_input' => $certificationsBlock,
            'languages_input' => CvSourceText::spokenLanguages($resumeText, $language),
            'enhancement_context' => [
                'analysis_id' => $analysis->id,
                'resume_text' => $resumeText,
                'score_total' => $analysis->score_total,
                'criteria' => $analysis->criteria ?? [],
                'weaknesses' => $analysis->weaknesses ?? [],
                'quick_wins' => $analysis->quick_wins ?? [],
                'ai_feedback' => $analysis->ai_feedback,
                'gap_answers' => $gapAnswers,
                'career_pivot' => $careerPivot,
            ],
        ];
    }

    /**
     * Extract content under an explicit section heading up to the next section
     * heading, avoiding arbitrary 7-line slicing that contaminates education_input
     * with summary or experience text.
     */
    private function extractHeadingSection(string $text, string $headingPattern): ?string
    {
        $lines = preg_split('/\R/u', $text) ?: [];
        $anyHeadingPattern = '/^(?:#{1,3}\s*)?(?:summary|professional\s+summary|objective|skills|core\s+skills|core\s+competencies|experience|work\s+experience|professional\s+experience|education|academic\s+background|certifications?|licenses?|projects?|languages?|awards?|courses?|الملخص(?:\s+المهني)?|المهارات(?:\s+الأساسية)?|الكفاءات\s+الأساسية|الخبرات(?:\s+العملية|\s+المهنية)?|الخبرة\s+المهنية|التعليم|المؤهلات(?:\s+العلمية)?|الشهادات(?:\s+والدورات)?|المشاريع|اللغات|التطوير\s+المهني)\s*:?$/iu';

        $capturing = false;
        $headingLevel = 2;
        $captured = [];

        foreach ($lines as $rawLine) {
            $trimmed = CvSourceText::canonicalHeading(trim((string) $rawLine));

            if (! $capturing) {
                if ($trimmed !== '' && preg_match($headingPattern, $trimmed)) {
                    $capturing = true;
                    $headingLevel = preg_match('/^(#{1,3})\s/u', $trimmed, $m) ? strlen($m[1]) : 2;
                }

                continue;
            }

            if ($trimmed !== '') {
                if (preg_match($anyHeadingPattern, $trimmed)) {
                    break;
                }
                if (preg_match('/^(#{1,3})\s/u', $trimmed, $m) && strlen($m[1]) <= $headingLevel) {
                    break;
                }

                $captured[] = $trimmed;
            }
        }

        $joined = trim(implode("\n", $captured));

        return $joined === '' ? null : $joined;
    }

    private function analysisExperienceInput(CvAnalysis $analysis): string
    {
        return $analysis->resume_text;
    }

    /**
     * The name in the CV header, else the account name.
     */
    private function guessFullName(string $resumeText, string $accountName = ''): string
    {
        $name = CvSourceText::candidateName($resumeText);
        if ($name !== null) {
            return $name;
        }

        return trim($accountName) !== '' ? trim($accountName) : 'صاحب السيرة';
    }

    private function firstMatch(string $pattern, string $text): ?string
    {
        preg_match($pattern, $text, $matches);

        return $matches[0] ?? null;
    }

    private function extractPhone(string $text): ?string
    {
        $cleaned = preg_replace([
            '/(?<!\d)(?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}\s*[-–—\/]\s*(?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])\s*[-–—\/]\s*(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}[.\/-](?:0?[1-9]|1[0-2])[.\/-](?:0?[1-9]|[12]\d|3[01])(?!\d)/u',
            '/(?<!\d)(?:0?[1-9]|[12]\d|3[01])[.\/-](?:0?[1-9]|1[0-2])[.\/-](?:19|20)\d{2}(?!\d)/u',
            '/(?<!\d)(?:19|20)\d{2}\s*[-–—\/]\s*(?:19|20)\d{2}(?!\d)/u',
        ], ' ', $text) ?? $text;

        if (! preg_match_all('/(?<!\d)(\+?\d[\d\s\-().]{7,18}\d)(?!\d)/u', $cleaned, $matches)) {
            return null;
        }

        foreach ($matches[1] as $candidate) {
            $digits = preg_replace('/\D/', '', $candidate) ?? '';
            $digitCount = strlen($digits);

            if ($digitCount >= 9 && $digitCount <= 15) {
                return trim($candidate);
            }
        }

        return null;
    }

    private function detectLanguage(string $text): string
    {
        // The improver's rule, so one CV never gets two languages: an Arabic name is not an Arabic CV.
        return app(CvImproverSuggestionService::class)->resolveLanguage($text);
    }

    private function filledValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function reportAiFailure(
        Throwable $exception,
        string $operation,
        int $startedAt,
        ?int $userId = null,
    ): void {
        $provider = CachedCvAiProvider::activeProvider();

        app(ErrorReporter::class)->captureAiFailure(
            exception: $exception,
            operation: $operation,
            model: CachedCvAiProvider::modelForProvider($provider),
            durationMs: (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000)),
            userId: $userId ?? request()->user()?->id,
        );
    }

    private function localTemplate(array $data): string
    {
        $experienceInput = trim((string) ($data['experience_input'] ?? ''));
        $projectsInput = trim((string) ($data['projects_input'] ?? ''));
        $languagesInput = trim((string) ($data['languages_input'] ?? ''));

        if ($data['language'] === 'ar') {
            $summary = $data['summary_input'] ?: "متخصص في {$data['target_job_title']} مع خبرة عملية في تنفيذ مشاريع تقنية ونتائج قابلة للقياس.";
            $experience = $experienceInput !== '' ? "\n\n## الخبرات العملية\n{$experienceInput}" : '';
            $projects = $projectsInput !== '' ? "\n\n## المشاريع\n{$projectsInput}" : '';
            $certifications = $data['certifications_input'] ? "\n\n## الشهادات والدورات\n{$data['certifications_input']}" : '';
            $languages = $languagesInput !== '' ? "\n\n## اللغات\n{$languagesInput}" : '';

            return <<<MARKDOWN
## الملخص المهني
{$summary}

## المهارات الأساسية
{$data['skills_input']}{$experience}{$projects}

## التعليم
{$data['education_input']}{$certifications}{$languages}
MARKDOWN;
        }

        $summary = $data['summary_input'] ?: "Professional {$data['target_job_title']} with hands-on experience and measurable impact across relevant projects.";
        $experience = $experienceInput !== '' ? "\n\n## Experience\n{$experienceInput}" : '';
        $projects = $projectsInput !== '' ? "\n\n## Projects\n{$projectsInput}" : '';
        $certifications = $data['certifications_input'] ? "\n\n## Certifications\n{$data['certifications_input']}" : '';
        $languages = $languagesInput !== '' ? "\n\n## Languages\n{$languagesInput}" : '';

        return <<<MARKDOWN
## Professional Summary
{$summary}

## Core Skills
{$data['skills_input']}{$experience}{$projects}

## Education
{$data['education_input']}{$certifications}{$languages}
MARKDOWN;
    }
}
