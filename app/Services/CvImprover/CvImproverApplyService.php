<?php

namespace App\Services\CvImprover;

use App\Contracts\CvAiProvider;
use App\Cv\CvDocument;
use App\Cv\LegacySectionParser;
use App\Cv\SpokenLanguages;
use App\Enums\AiStatus;
use App\Exceptions\SubscriptionRequiredException;
use App\Models\CvAnalysis;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Services\Ai\PostGenerationInvariantChecker;
use App\Services\Ats\ScoreInput;
use App\Services\AtsScoringService;
use App\Services\Subscriptions\SubscriptionGate;
use App\Support\CvMarkdownIdentityBlock;
use App\Support\CvSourceText;
use App\Support\Idempotency;
use App\Support\SafeAiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Applies user-approved improvement suggestions (with strict hallucination guards
 * and free/Premium entitlement enforcement) and converts the result into a real
 * GeneratedCv rendered in Sirati's template pipeline.
 */
final class CvImproverApplyService
{
    public function __construct(
        private readonly CvImproverSuggestionService $suggestionService,
        private readonly AtsScoringService $scorer,
        private readonly SubscriptionGate $gate,
        private readonly CvAiProvider $openAi,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     generated_cv: GeneratedCv,
     *     replayed?: bool,
     *     applied_suggestion_keys: list<string>,
     *     confirmed_fact_keys: list<string>,
     *     template: ?string,
     *     score_before: int,
     *     score_after: int,
     *     score_delta: int
     * }
     */
    public function apply(User $user, CvAnalysis $analysis, array $input, ?Request $request = null): array
    {
        // Rule 7: Fail closed when monetization config is unset/malformed outside local/testing.
        $this->gate->isEnforced();

        $templateSlug = isset($input['template']) && is_string($input['template']) && trim($input['template']) !== ''
            ? trim($input['template'])
            : null;

        // Idempotency fast-path replay before AI calls or quota deduction.
        if ($request !== null) {
            $existing = Idempotency::find($request, GeneratedCv::query());
            if ($existing instanceof GeneratedCv) {
                return $this->replayResponse($existing, $analysis);
            }
        }

        $languageOverride = isset($input['language']) && is_string($input['language'])
            ? $input['language']
            : null;
        $language = $this->suggestionService->resolveLanguage((string) $analysis->resume_text, $languageOverride);

        $suggestionKeys = array_values(array_unique(array_map('strval', $input['suggestion_keys'] ?? [])));
        $confirmedFactKeys = array_values(array_unique(array_map('strval', $input['confirmed_fact_keys'] ?? [])));
        $gapAnswers = is_array($input['gap_answers'] ?? null) ? $input['gap_answers'] : [];

        $catalog = $this->suggestionService->resolveSuggestionsForApply($analysis, $user, $language);
        $contact = $this->suggestionService->extractContact((string) $analysis->resume_text, (string) $user->name, $language);

        // Single authorization & hallucination-guard path for suggestion_keys, gap_answers, and contact overrides.
        $this->assertApplicable($user, $catalog, $suggestionKeys, $confirmedFactKeys, $gapAnswers, $input, $contact);

        // Fast-path quota pre-check before building document or invoking AI.
        $this->gate->assertCanGenerateCv($user);

        // Build improved structured payload & deterministic fallback markdown.
        $payload = $this->buildImprovedPayload($analysis, $user, $catalog, $suggestionKeys, $gapAnswers, $input, $language, $contact);
        $markdown = $this->buildImprovedMarkdown($payload, $language);
        $headline = (string) $payload['target_job_title'];
        $aiOutputMeta = [
            'source' => 'cv_improver',
            'mode' => 'deterministic',
            'applied_suggestion_keys' => $suggestionKeys,
            'confirmed_fact_keys' => $confirmedFactKeys,
        ];
        $aiError = null;

        // High-accuracy hybrid AI restructuring (when AI provider is configured)
        // guarded by PostGenerationInvariantChecker so ZERO facts are dropped or fabricated.
        if ($this->openAi->isConfigured()) {
            $aiDraft = $this->tryAiStructuredEnhancement($analysis, $payload, $catalog, $suggestionKeys, $gapAnswers, $language);
            if ($aiDraft['markdown'] !== null) {
                $markdown = $aiDraft['markdown'];
                if ($aiDraft['headline'] !== null && $aiDraft['headline'] !== '') {
                    $headline = $aiDraft['headline'];
                }
                $aiOutputMeta = [
                    ...($aiDraft['output'] ?? []),
                    'source' => 'cv_improver',
                    'mode' => 'ai_verified',
                    'applied_suggestion_keys' => $suggestionKeys,
                    'confirmed_fact_keys' => $confirmedFactKeys,
                ];
            } elseif ($aiDraft['error'] !== null) {
                $aiError = $aiDraft['error'];
            }
        }

        $markdown = CvMarkdownIdentityBlock::strip(
            $markdown,
            (string) $payload['full_name'],
            (string) $payload['target_job_title'],
            [
                (string) ($payload['email'] ?? ''),
                (string) ($payload['phone'] ?? ''),
                (string) ($payload['linkedin'] ?? ''),
            ],
        );

        $score = $this->scorer->scoreInput(ScoreInput::fromMarkdownWithIdentity(
            bodyMarkdown: $markdown,
            targetJobTitle: (string) $payload['target_job_title'],
            fullName: (string) $payload['full_name'],
            email: $payload['email'],
            phone: $payload['phone'],
            linkedin: $payload['linkedin'],
            location: $payload['location'],
            jobDescription: $payload['job_description_input'],
        ));

        $document = CvDocument::fromLegacy($payload)->overlayGeneratedMarkdown(
            $markdown,
            $language,
            $headline,
            $payload,
        );

        $attributes = [
            'user_id' => $user->id,
            'source_analysis_id' => $analysis->id,
            'idempotency_key' => $request !== null ? Idempotency::key($request) : null,
            'full_name' => $payload['full_name'],
            'email' => $payload['email'],
            'phone' => $payload['phone'],
            'linkedin' => $payload['linkedin'],
            'location' => $payload['location'],
            'target_job_title' => $payload['target_job_title'],
            'job_description_input' => $payload['job_description_input'],
            'language' => $language,
            'summary_input' => $payload['summary_input'],
            'skills_input' => $payload['skills_input'],
            'experience_input' => $payload['experience_input'],
            'education_input' => $payload['education_input'],
            'certifications_input' => $payload['certifications_input'],
            'generated_markdown' => $markdown,
            'form_payload' => [
                ...$payload,
                ...($templateSlug !== null ? ['template' => $templateSlug] : []),
                'cv_improver_audit' => [
                    'analysis_id' => $analysis->id,
                    'applied_suggestion_keys' => $suggestionKeys,
                    'confirmed_fact_keys' => $confirmedFactKeys,
                ],
            ],
            'document' => $document->toArray(),
            'ai_status' => AiStatus::Completed,
            'ai_output' => $aiOutputMeta,
            'ai_error' => $aiError,
            'score_total' => $score['total'],
            'grade' => $score['grade'],
            'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
            'criteria' => $score['criteria'],
        ];

        // Atomic per-user lock + idempotency + quota assertion + GeneratedCv insert.
        [$generatedCv, $replayed] = DB::transaction(function () use ($user, $attributes, $request): array {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($request !== null) {
                $existing = Idempotency::find($request, GeneratedCv::query());
                if ($existing instanceof GeneratedCv) {
                    return [$existing, true];
                }
            }

            $this->gate->assertCanGenerateCv($lockedUser);

            if ($request !== null) {
                $created = Idempotency::firstOrCreate($request, GeneratedCv::query(), static fn (): GeneratedCv => GeneratedCv::create($attributes));
                assert($created instanceof GeneratedCv);

                return [$created, ! $created->wasRecentlyCreated];
            }

            return [GeneratedCv::create($attributes), false];
        });

        if ($replayed) {
            return $this->replayResponse($generatedCv, $analysis);
        }

        $scoreBefore = (int) $analysis->score_total;
        $scoreAfter = (int) $generatedCv->score_total;

        return [
            'generated_cv' => $generatedCv,
            'replayed' => false,
            'applied_suggestion_keys' => $suggestionKeys,
            'confirmed_fact_keys' => $confirmedFactKeys,
            'template' => $templateSlug,
            'score_before' => $scoreBefore,
            'score_after' => $scoreAfter,
            'score_delta' => $scoreAfter - $scoreBefore,
        ];
    }

    /**
     * Centralizes idempotent replay validation and response hydration so replays
     * never cross analyses and always return the originally persisted audit & template.
     *
     * @return array{
     *     generated_cv: GeneratedCv,
     *     replayed: bool,
     *     applied_suggestion_keys: list<string>,
     *     confirmed_fact_keys: list<string>,
     *     template: ?string,
     *     score_before: int,
     *     score_after: int,
     *     score_delta: int
     * }
     */
    private function replayResponse(GeneratedCv $existing, CvAnalysis $analysis): array
    {
        if ($existing->source_analysis_id === null || (int) $existing->source_analysis_id !== (int) $analysis->id) {
            abort(409, 'Idempotency-Key has already been used for a different analysis.');
        }

        $scoreBefore = (int) $analysis->score_total;
        $scoreAfter = (int) $existing->score_total;
        $storedTemplate = data_get($existing->form_payload, 'template');
        $storedApplied = data_get($existing->form_payload, 'cv_improver_audit.applied_suggestion_keys', []);
        $storedConfirmed = data_get($existing->form_payload, 'cv_improver_audit.confirmed_fact_keys', []);

        return [
            'generated_cv' => $existing,
            'replayed' => true,
            'applied_suggestion_keys' => is_array($storedApplied) ? array_values(array_map('strval', $storedApplied)) : [],
            'confirmed_fact_keys' => is_array($storedConfirmed) ? array_values(array_map('strval', $storedConfirmed)) : [],
            'template' => is_string($storedTemplate) && trim($storedTemplate) !== '' ? trim($storedTemplate) : null,
            'score_before' => $scoreBefore,
            'score_after' => $scoreAfter,
            'score_delta' => $scoreAfter - $scoreBefore,
        ];
    }

    /**
     * Unified authorization & anti-hallucination gate covering suggestion_keys,
     * gap_answers, and contact overrides so none can bypass Premium locks or fact confirmation.
     *
     * @param  array<string, array<string, mixed>>  $catalog
     * @param  list<string>  $suggestionKeys
     * @param  list<string>  $confirmedFactKeys
     * @param  array<string, mixed>  $gapAnswers
     * @param  array<string, mixed>  $overrides
     * @param  array{full_name: string, email: ?string, phone: ?string, linkedin: ?string}  $contact
     */
    private function assertApplicable(
        User $user,
        array $catalog,
        array $suggestionKeys,
        array $confirmedFactKeys,
        array $gapAnswers,
        array $overrides,
        array $contact,
    ): void {
        foreach ($suggestionKeys as $key) {
            if (! isset($catalog[$key])) {
                throw ValidationException::withMessages([
                    'suggestion_keys' => ["Unknown suggestion key: {$key}"],
                ])->errorBag('INVALID_SUGGESTION_KEY');
            }

            if (($catalog[$key]['locked'] ?? false) === true) {
                throw new SubscriptionRequiredException(
                    feature: 'cv_improver_suggestions',
                    messageKey: 'serverPaywallEnhance',
                );
            }
        }

        if (array_diff($confirmedFactKeys, $suggestionKeys) !== []) {
            throw ValidationException::withMessages([
                'confirmed_fact_keys' => ['Confirmed fact keys must be a subset of selected suggestion_keys.'],
            ]);
        }

        foreach ($confirmedFactKeys as $key) {
            if (($catalog[$key]['requires_fact_confirmation'] ?? false) !== true) {
                throw ValidationException::withMessages([
                    'confirmed_fact_keys' => ["Suggestion '{$key}' does not require fact confirmation."],
                ]);
            }
        }

        foreach ($suggestionKeys as $key) {
            $requiresFact = (bool) ($catalog[$key]['requires_fact_confirmation'] ?? false);
            if ($requiresFact && ! in_array($key, $confirmedFactKeys, true)) {
                throw ValidationException::withMessages([
                    'confirmed_fact_keys' => ["Suggestion '{$key}' requires explicit fact confirmation before applying."],
                ])->errorBag('FACT_CONFIRMATION_REQUIRED');
            }
        }

        // Gate gap_answers fields against their corresponding catalog suggestions.
        $gapFieldToSuggestionKey = [
            'confirmed_keywords' => 'skills_add_missing',
            'transferable_skills' => 'skills_add_missing',
            'metric_answers' => 'exp_quantify_1',
            'experience_dates' => 'experience_add_dates',
            'linkedin' => 'contact_add_linkedin',
        ];

        $overrideLinkedin = $this->filled($overrides['linkedin'] ?? null);
        $effectiveLinkedin = $overrideLinkedin ?? $this->filled($gapAnswers['linkedin'] ?? null);

        foreach ($gapFieldToSuggestionKey as $gapField => $requiredKey) {
            if ($gapField === 'linkedin') {
                $hasValue = $effectiveLinkedin !== null;
                $fieldLabel = $overrideLinkedin !== null ? 'linkedin' : 'gap_answers.linkedin';
            } else {
                $value = $gapAnswers[$gapField] ?? null;
                $hasValue = is_array($value) ? $value !== [] : $this->filled($value) !== null;
                $fieldLabel = "gap_answers.{$gapField}";
            }

            if (! $hasValue) {
                continue;
            }

            if (! isset($catalog[$requiredKey])) {
                // Fail closed when contact_add_linkedin is absent (e.g. dropped by MAX_GAPS=5)
                // and the source CV has no existing LinkedIn URL.
                if ($gapField === 'linkedin' && $this->filled($contact['linkedin'] ?? null) === null) {
                    if (! $this->gate->hasFullAccess($user)) {
                        throw new SubscriptionRequiredException(
                            feature: 'cv_improver_suggestions',
                            messageKey: 'serverPaywallEnhance',
                        );
                    }

                    throw ValidationException::withMessages([
                        'confirmed_fact_keys' => ["Applying {$fieldLabel} requires selecting and confirming '{$requiredKey}'."],
                    ])->errorBag('FACT_CONFIRMATION_REQUIRED');
                }

                continue;
            }

            if (($catalog[$requiredKey]['locked'] ?? false) === true) {
                throw new SubscriptionRequiredException(
                    feature: 'cv_improver_suggestions',
                    messageKey: 'serverPaywallEnhance',
                );
            }

            $requiresFact = (bool) ($catalog[$requiredKey]['requires_fact_confirmation'] ?? false);
            if ($requiresFact && (! in_array($requiredKey, $suggestionKeys, true) || ! in_array($requiredKey, $confirmedFactKeys, true))) {
                throw ValidationException::withMessages([
                    'confirmed_fact_keys' => ["Applying {$fieldLabel} requires selecting and confirming '{$requiredKey}'."],
                ])->errorBag('FACT_CONFIRMATION_REQUIRED');
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $catalog
     * @param  list<string>  $suggestionKeys
     * @param  array<string, mixed>  $gapAnswers
     * @param  array<string, mixed>  $overrides
     * @param  array{full_name: string, email: ?string, phone: ?string, linkedin: ?string}|null  $contact
     * @return array<string, mixed>
     */
    private function buildImprovedPayload(
        CvAnalysis $analysis,
        User $user,
        array $catalog,
        array $suggestionKeys,
        array $gapAnswers,
        array $overrides,
        string $language,
        ?array $contact = null,
    ): array {
        $resumeText = (string) $analysis->resume_text;
        $contact ??= $this->suggestionService->extractContact($resumeText, (string) $user->name, $language);

        $fullName = $this->filled($overrides['full_name'] ?? null) ?? $contact['full_name'];
        $email = $this->filled($overrides['email'] ?? null) ?? $contact['email'];
        $phone = $this->filled($overrides['phone'] ?? null) ?? $contact['phone'];
        $linkedin = $this->filled($overrides['linkedin'] ?? null)
            ?? $this->filled($gapAnswers['linkedin'] ?? null)
            ?? $contact['linkedin'];
        $location = $this->filled($overrides['location'] ?? null);

        $targetJobTitle = $this->filled($gapAnswers['target_job_title'] ?? null)
            ?? (string) $analysis->target_job_title;
        $jobDescription = $this->filled($gapAnswers['job_description'] ?? null)
            ?? $this->filled($analysis->job_description_input);

        // Extract original sections cleanly (preserving blank lines and recognizing variant headings).
        $summary = $this->suggestionService->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:summary|professional\s+summary|executive\s+summary|objective|career\s+objective|profile|about\s+me|الملخص(?:\s+المهني)?|نبذة(?:\s+عن[ي])?)\s*:?$/iu',
        ) ?? '';

        $experience = $this->suggestionService->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:professional\s+experience|work\s+experience|experience|work\s+history|career\s+history|employment\s+history|الخبرات\s+العملية|الخبرة\s+المهنية|الخبرات\s+المهنية|الخبرات\s+الوظيفية|الخبرات)\s*:?$/iu',
        );

        $education = $this->suggestionService->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:education|academic\s+background|التعليم|المؤهلات(?:\s+العلمية)?)\s*:?$/iu',
        ) ?? '';

        $certifications = $this->suggestionService->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:certifications?|licenses?(?:\s*&\s*certifications?)?|الشهادات(?:\s+والدورات)?|الدورات\s+والشهادات)\s*:?$/iu',
        );

        $rawSkillsSection = $this->suggestionService->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:skills|core\s+skills|core\s+competencies|technical\s+skills|المهارات(?:\s+الأساسية|\s+التقنية)?|الكفاءات\s+الأساسية)\s*:?$/iu',
        );

        $projects = $this->suggestionService->extractHeadingSection(
            $resumeText,
            '/^(?:#{1,3}\s*)?(?:projects?|key\s+projects?|المشاريع(?:\s+البارزة)?)\s*:?$/iu',
        );

        $languages = $this->sanitizeExtractedLanguages(
            $this->suggestionService->extractHeadingSection(
                $resumeText,
                '/^(?:#{1,3}\s*)?(?:languages?|اللغات)\s*:?$/iu',
            ),
            $language,
        ) ?? CvSourceText::spokenLanguages($resumeText, $language); // "Skills & Languages", or a "Languages:" line

        $allExtraSections = $this->suggestionService->extractExtraSections($resumeText);
        // Filter out Projects and Languages from extra_sections since they are promoted to first-class inputs.
        $extraSections = array_values(array_filter(
            $allExtraSections,
            static fn (array $sec): bool => ! preg_match('/^(?:projects?|key\s+projects?|languages?|المشاريع(?:\s+البارزة)?|اللغات)$/iu', trim($sec['heading'])),
        ));

        // Avoid dumping the whole raw CV into Experience when other sections already exist.
        if ($experience === null) {
            $hasAnyOtherSection = $summary !== ''
                || $education !== ''
                || $rawSkillsSection !== null
                || $certifications !== null
                || $projects !== null
                || $languages !== null
                || $extraSections !== [];
            $experience = $hasAnyOtherSection ? '' : $resumeText;
        }

        // Preserve all original CV skills alongside keywords_found & confirmed additions (case-insensitive dedupe).
        $originalSkills = $this->parseSkillsText($rawSkillsSection);
        $hasExplicitSkillConfirmation = (array_key_exists('confirmed_keywords', $gapAnswers) && is_array($gapAnswers['confirmed_keywords']))
            || (array_key_exists('transferable_skills', $gapAnswers) && is_array($gapAnswers['transferable_skills']))
            || (array_key_exists('confirmed_keywords', $overrides) && is_array($overrides['confirmed_keywords']))
            || (array_key_exists('transferable_skills', $overrides) && is_array($overrides['transferable_skills']));

        $skills = $this->dedupeSkills([
            ...$originalSkills,
            ...($analysis->keywords_found ?? []),
            ...$this->stringList($gapAnswers['confirmed_keywords'] ?? []),
            ...$this->stringList($gapAnswers['transferable_skills'] ?? []),
        ]);

        // Apply selected suggestions deterministically and track rewritten bullets for metric matching.
        $rewrittenBullets = [];
        $organizeSkills = false;
        foreach ($suggestionKeys as $key) {
            $item = $catalog[$key];
            if ($key === 'summary_strengthen' && is_string($item['after'] ?? null)) {
                $summary = $item['after'];
            } elseif (str_starts_with($key, 'exp_action_verb_') && is_string($item['before'] ?? null) && is_string($item['after'] ?? null)) {
                $experience = $this->replaceOnce($experience, $item['before'], $item['after']);
                $rewrittenBullets[$item['before']] = $item['after'];
            } elseif ($key === 'skills_add_missing') {
                if (! $hasExplicitSkillConfirmation) {
                    $missing = $this->stringList($item['meta']['missing_keywords'] ?? []);
                    $skills = $this->dedupeSkills([...$skills, ...$missing]);
                }
            } elseif ($key === 'skills_organize_ats') {
                $organizeSkills = true;
            }
        }

        // Apply optional metric_answers from gap_answers (matching original or verb-rewritten bullet).
        if (is_array($gapAnswers['metric_answers'] ?? null)) {
            foreach ($gapAnswers['metric_answers'] as $metricAnswer) {
                if (! is_array($metricAnswer)) {
                    continue;
                }
                $metric = $this->filled($metricAnswer['metric'] ?? null);
                $originalBullet = $this->filled($metricAnswer['original_bullet'] ?? null);
                if ($metric === null) {
                    continue;
                }
                $targetBullet = ($originalBullet !== null && isset($rewrittenBullets[$originalBullet]))
                    ? $rewrittenBullets[$originalBullet]
                    : $originalBullet;
                if ($targetBullet !== null && str_contains($experience, $targetBullet)) {
                    $experience = $this->replaceOnce($experience, $targetBullet, "{$targetBullet} ({$metric})");
                } else {
                    $experience = trim($experience)."\n- {$metric}";
                }
            }
        }

        // Apply optional experience_dates from gap_answers
        $experienceDates = $this->filled($gapAnswers['experience_dates'] ?? null);
        if ($experienceDates !== null && ! str_contains($experience, $experienceDates)) {
            $experience = trim($experience)."\n({$experienceDates})";
        }

        $skillsInput = $organizeSkills && $skills !== []
            ? implode(', ', $skills)
            : ($skills !== [] ? implode(', ', $skills) : '');

        return [
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone,
            'linkedin' => $linkedin,
            'location' => $location,
            'target_job_title' => $targetJobTitle,
            'job_description_input' => $jobDescription,
            'language' => $language,
            'summary_input' => $summary,
            'skills_input' => $skillsInput,
            'experience_input' => $experience,
            'education_input' => $education,
            'certifications_input' => $certifications,
            'projects_input' => $projects,
            'languages_input' => $languages,
            'extra_sections' => $extraSections,
        ];
    }

    /**
     * Runs AI structuring via `enhanceFromAnalysis` and validates strict factuality
     * invariants (zero dropped source metrics, zero fabricated metrics). Falls back
     * cleanly to deterministic output on any error or invariant failure.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, array<string, mixed>>  $catalog
     * @param  list<string>  $suggestionKeys
     * @param  array<string, mixed>  $gapAnswers
     * @return array{markdown: ?string, headline: ?string, output: ?array<string, mixed>, error: ?string}
     */
    private function tryAiStructuredEnhancement(
        CvAnalysis $analysis,
        array $payload,
        array $catalog,
        array $suggestionKeys,
        array $gapAnswers,
        string $language,
    ): array {
        $approvedEdits = [];
        foreach ($suggestionKeys as $key) {
            if (isset($catalog[$key])) {
                $approvedEdits[] = [
                    'key' => $key,
                    'section' => $catalog[$key]['section'] ?? '',
                    'title' => $catalog[$key]['title'] ?? '',
                    'after' => $catalog[$key]['after'] ?? null,
                ];
            }
        }

        // Compose factual source text strictly from the improved/confirmed payload
        // so unconfirmed or locked suggestions are never injected by AI.
        $aiPayload = [
            'mode' => 'enhance_from_analysis',
            'full_name' => $payload['full_name'],
            'email' => $payload['email'],
            'phone' => $payload['phone'],
            'linkedin' => $payload['linkedin'],
            'location' => $payload['location'],
            'target_job_title' => $payload['target_job_title'],
            'job_description_input' => $payload['job_description_input'],
            'language' => $language,
            'summary_input' => $payload['summary_input'],
            'skills_input' => $payload['skills_input'],
            'experience_input' => $payload['experience_input'],
            'education_input' => $payload['education_input'],
            'certifications_input' => $payload['certifications_input'],
            'projects_input' => $payload['projects_input'],
            'languages_input' => $payload['languages_input'],
            'extra_sections' => $payload['extra_sections'] ?? [],
            'enhancement_context' => [
                'analysis_id' => $analysis->id,
                'resume_text' => $this->buildImprovedMarkdown($payload, $language),
                'score_total' => $analysis->score_total,
                'approved_suggestions' => $approvedEdits,
                'gap_answers' => $gapAnswers,
            ],
        ];

        $factCheckPayload = $aiPayload;
        $extraFacts = [];
        foreach (($payload['extra_sections'] ?? []) as $extra) {
            if (! is_array($extra)) {
                continue;
            }
            $heading = trim((string) ($extra['heading'] ?? ''));
            $body = trim((string) ($extra['body'] ?? ''));
            if ($heading !== '' || $body !== '') {
                $extraFacts[] = trim($heading."\n".$body);
            }
        }
        if ($extraFacts !== []) {
            $factCheckPayload['summary_input'] = trim(
                ((string) ($factCheckPayload['summary_input'] ?? ''))."\n".implode("\n", $extraFacts),
            );
        }

        $checker = new PostGenerationInvariantChecker;

        try {
            $aiOutput = $this->openAi->enhanceFromAnalysis($aiPayload);
            $candidateMarkdown = trim((string) ($aiOutput['cv_markdown'] ?? ''));
            if ($candidateMarkdown === '') {
                return ['markdown' => null, 'headline' => null, 'output' => null, 'error' => null];
            }

            $sourceCheck = $checker->check($candidateMarkdown, $aiPayload);
            $factCheck = $checker->checkGeneratedCv($candidateMarkdown, $factCheckPayload);
            $issues = array_values(array_unique([
                ...$sourceCheck['all_missing'],
                ...$factCheck['all_issues'],
            ]));

            if ($issues !== []) {
                $retryOutput = $this->openAi->enhanceFromAnalysis([
                    ...$aiPayload,
                    '_invariant_corrections' => $issues,
                ]);
                $retryMarkdown = trim((string) ($retryOutput['cv_markdown'] ?? ''));
                if ($retryMarkdown !== '') {
                    $retrySource = $checker->check($retryMarkdown, $aiPayload);
                    $retryFact = $checker->checkGeneratedCv($retryMarkdown, $factCheckPayload);
                    if ($retrySource['passed'] && $retryFact['passed']) {
                        $aiOutput = $retryOutput;
                        $candidateMarkdown = $retryMarkdown;
                        $issues = [];
                    }
                }
            }

            // Never return fabricated metrics to the user — fall back to deterministic output if retry still failed.
            if ($issues !== []) {
                Log::warning('cv_improver.ai_invariant_fallback', [
                    'analysis_id' => $analysis->id,
                    'issue_count' => count($issues),
                ]);

                return ['markdown' => null, 'headline' => null, 'output' => null, 'error' => null];
            }

            return [
                'markdown' => SpokenLanguages::restoreInMarkdown($candidateMarkdown, (string) ($payload['languages_input'] ?? ''), $language),
                'headline' => is_string($aiOutput['headline'] ?? null) ? trim($aiOutput['headline']) : null,
                'output' => $aiOutput,
                'error' => null,
            ];
        } catch (Throwable $e) {
            Log::warning('cv_improver.ai_enhancement_fallback', [
                'analysis_id' => $analysis->id,
                'exception_class' => $e::class,
            ]);

            return [
                'markdown' => null,
                'headline' => null,
                'output' => null,
                'error' => SafeAiError::sanitize($e->getMessage(), $language),
            ];
        }
    }

    /**
     * Canonical markdown matching `CvMarkdownFormat` so `LegacySectionParser`
     * parses every section with 100% accuracy.
     *
     * @param  array<string, mixed>  $data
     */
    private function buildImprovedMarkdown(array $data, string $language): string
    {
        $summary = trim((string) ($data['summary_input'] ?? ''));
        $skills = trim((string) ($data['skills_input'] ?? ''));
        $experience = trim((string) ($data['experience_input'] ?? ''));
        $education = trim((string) ($data['education_input'] ?? ''));
        $certifications = trim((string) ($data['certifications_input'] ?? ''));
        $projects = trim((string) ($data['projects_input'] ?? ''));
        $languages = trim((string) ($data['languages_input'] ?? ''));
        $extraSections = is_array($data['extra_sections'] ?? null) ? $data['extra_sections'] : [];

        $sections = [];
        if ($language === 'ar') {
            if ($summary !== '') {
                $sections[] = "## الملخص المهني\n{$summary}";
            }
            if ($skills !== '') {
                $sections[] = "## الكفاءات الأساسية\n{$skills}";
            }
            if ($experience !== '') {
                $sections[] = "## الخبرة المهنية\n{$experience}";
            }
            if ($education !== '') {
                $sections[] = "## التعليم\n{$education}";
            }
            if ($certifications !== '') {
                $sections[] = "## الشهادات\n{$certifications}";
            }
            if ($projects !== '') {
                $sections[] = "## المشاريع\n{$projects}";
            }
            if ($languages !== '') {
                $sections[] = "## اللغات\n{$languages}";
            }
        } else {
            if ($summary !== '') {
                $sections[] = "## Professional Summary\n{$summary}";
            }
            if ($skills !== '') {
                $sections[] = "## Core Competencies\n{$skills}";
            }
            if ($experience !== '') {
                $sections[] = "## Professional Experience\n{$experience}";
            }
            if ($education !== '') {
                $sections[] = "## Education\n{$education}";
            }
            if ($certifications !== '') {
                $sections[] = "## Certifications\n{$certifications}";
            }
            if ($projects !== '') {
                $sections[] = "## Projects\n{$projects}";
            }
            if ($languages !== '') {
                $sections[] = "## Languages\n{$languages}";
            }
        }

        // Preserve all remaining non-core sections (Awards, Courses, Volunteering, etc.) verbatim.
        foreach ($extraSections as $extra) {
            if (! is_array($extra)) {
                continue;
            }
            $heading = trim((string) ($extra['heading'] ?? ''));
            $body = trim((string) ($extra['body'] ?? ''));
            if ($heading !== '' && $body !== '') {
                $sections[] = "## {$heading}\n{$body}";
            }
        }

        return implode("\n\n", $sections);
    }

    /**
     * Strip icon-font/emoji glyphs from an extracted Languages section. When prose is mixed in
     * (a closing sentence, or 2-column PDF extraction) only the real languages are kept, so neither
     * the AI payload nor the deterministic fallback turns paragraphs into language entries.
     */
    private function sanitizeExtractedLanguages(?string $rawLanguages, string $language): ?string
    {
        if ($rawLanguages === null || trim($rawLanguages) === '') {
            return null;
        }

        // Strip emoji / pictographs / PUA icon-font glyphs and drop symbol-only lines.
        $withoutGlyphs = (string) preg_replace('/[\p{So}\p{Co}\x{FE0E}\x{FE0F}\x{200D}]+/u', '', $rawLanguages);
        $lines = array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), preg_split('/\R/u', $withoutGlyphs) ?: []),
            static fn (string $line): bool => $line !== '' && preg_match('/\p{L}/u', $line) === 1,
        ));

        if ($lines === []) {
            return null;
        }

        $cleaned = implode("\n", $lines);
        if (mb_strlen($cleaned, 'UTF-8') > 400) {
            return SpokenLanguages::salvage($cleaned, $language);
        }

        $parsed = LegacySectionParser::languages($cleaned, $language);
        if ($parsed === [] || count($parsed) > 12 || SpokenLanguages::isMixed($parsed)) {
            return SpokenLanguages::salvage($cleaned, $language);
        }

        foreach ($parsed as $entry) {
            $name = trim($entry->name->resolve($language));
            $wordCount = count(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if (
                mb_strlen($name, 'UTF-8') > 45
                || $wordCount >= 5
                || preg_match('/[.!?؟](?:\s|$)/u', $name) === 1
            ) {
                return SpokenLanguages::salvage($cleaned, $language);
            }
        }

        return $cleaned;
    }

    /**
     * @return list<string>
     */
    private function parseSkillsText(?string $rawSkills): array
    {
        if ($rawSkills === null || trim($rawSkills) === '') {
            return [];
        }

        $parts = preg_split('/(?:[,،|•●▪;]|\R)+/u', $rawSkills) ?: [];
        $skills = [];
        foreach ($parts as $part) {
            $cleaned = trim((string) preg_replace('/^[-*]\s+/u', '', trim($part)));
            if ($cleaned !== '' && mb_strlen($cleaned) <= 80) {
                $skills[] = $cleaned;
            }
        }

        return $skills;
    }

    /**
     * @param  array<mixed>  $items
     * @return list<string>
     */
    private function dedupeSkills(array $items): array
    {
        $seen = [];
        $result = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
            if ($trimmed === '') {
                continue;
            }
            $lower = mb_strtolower($trimmed, 'UTF-8');
            if (isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $result[] = $trimmed;
        }

        return $result;
    }

    private function replaceOnce(string $haystack, string $needle, string $replacement): string
    {
        if ($needle === '') {
            return $haystack;
        }
        $pos = mb_strpos($haystack, $needle, 0, 'UTF-8');
        if ($pos === false) {
            return $haystack;
        }

        return mb_substr($haystack, 0, $pos, 'UTF-8')
            .$replacement
            .mb_substr($haystack, $pos + mb_strlen($needle, 'UTF-8'), null, 'UTF-8');
    }

    private function filled(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '',
            $items,
        )));
    }
}
