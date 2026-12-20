<?php

namespace App\Jobs;

use App\Contracts\CvAiProvider;
use App\Cv\Certification;
use App\Cv\CustomSection;
use App\Cv\CvDocument;
use App\Cv\EducationEntry;
use App\Cv\ExperienceEntry;
use App\Cv\LanguageSkill;
use App\Cv\LocalizedText;
use App\Cv\PersonalDetails;
use App\Cv\Project;
use App\Cv\Skill;
use App\Enums\AiStatus;
use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Observers\GeneratedCvObserver;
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
        $this->onQueue(config('services.cv_ai.queue', 'ai'));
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
            // Normalize malformed UTF-8 once at the AI output boundary so /u regexes,
            // JSON storage, and CvTemplateRenderer::pdfFingerprint() never fail.
            $markdown = $this->sanitizeUtf8($markdown);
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
            $hasExistingDocument = is_array($generatedCv->document) && $generatedCv->document !== [];
            $existingDocument = $hasExistingDocument ? $generatedCv->cvDocument() : null;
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
            if ($existingDocument !== null) {
                $document = $this->preserveExistingDocumentFields($document, $existingDocument, $language);
            }

            // Re-check before saving: if cancelled, restored, or superseded while
            // the LLM call was in flight, discard stale output.
            $fresh = GeneratedCv::find($this->generatedCvId);
            if ($fresh === null || $this->status($fresh) !== AiStatus::Processing || $this->isSuperseded($fresh)) {
                return;
            }

            $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $completionData = [
                'generated_markdown' => $markdown,
                'document' => json_encode($document->toArray(), $jsonFlags),
                'ai_status' => AiStatus::Completed->value,
                'ai_output' => json_encode($output, $jsonFlags),
                'ai_error' => null,
                'score_total' => $score['total'],
                'grade' => $score['grade'],
                'scorer_version' => $score['scorer_version'] ?? AtsScoringService::SCORER_VERSION,
                'criteria' => json_encode($score['criteria'], $jsonFlags),
            ];

            $query = GeneratedCv::whereKey($fresh->id)
                ->where('ai_status', AiStatus::Processing->value);
            if ($this->expectedUpdatedAt !== null) {
                $query->where('updated_at', $fresh->getRawOriginal('updated_at'));
            }
            $affected = $query->update($completionData);
            if ($affected === 0) {
                return;
            }

            $fresh->refresh();
            app(GeneratedCvObserver::class)->updated($fresh);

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

    private function preserveExistingDocumentFields(CvDocument $document, CvDocument $existing, string $language): CvDocument
    {
        $mergeText = static fn (LocalizedText $current, LocalizedText $previous): LocalizedText => $language === 'en'
            ? new LocalizedText(
                ar: $current->ar !== '' ? $current->ar : $previous->ar,
                en: $current->en,
            )
            : new LocalizedText(
                ar: $current->ar,
                en: $current->en !== '' ? $current->en : $previous->en,
            );

        $mergeTexts = static function (array $current, array $previous) use ($mergeText): array {
            $merged = [];
            foreach ($current as $index => $item) {
                $merged[] = isset($previous[$index]) ? $mergeText($item, $previous[$index]) : $item;
            }

            return $merged;
        };

        $mergeByIdOrIndex = static function (?array $current, ?array $previous, callable $mergeItem): ?array {
            if ($current === null || $previous === null || $current === [] || $previous === []) {
                return $current;
            }

            $previousById = [];
            foreach ($previous as $item) {
                if (isset($item->id) && is_string($item->id) && $item->id !== '') {
                    $previousById[$item->id] = $item;
                }
            }

            $sameCount = count($current) === count($previous);
            $merged = [];
            foreach ($current as $index => $item) {
                $prior = null;
                if (isset($item->id) && is_string($item->id) && $item->id !== '' && isset($previousById[$item->id])) {
                    $prior = $previousById[$item->id];
                } elseif ($sameCount && isset($previous[$index])) {
                    $prior = $previous[$index];
                }
                $merged[] = $prior !== null ? $mergeItem($item, $prior) : $item;
            }

            return $merged;
        };

        $personal = new PersonalDetails(
            fullName: $mergeText($document->personal->fullName, $existing->personal->fullName),
            headline: $mergeText($document->personal->headline, $existing->personal->headline),
            email: $document->personal->email,
            phone: $document->personal->phone,
            linkedin: $document->personal->linkedin,
            location: $mergeText($document->personal->location, $existing->personal->location),
        );

        $customSections = $existing->customSections;
        if ($document->customSections !== null && $document->customSections !== []) {
            $sections = $existing->customSections ?? [];
            $existingTitles = array_map(
                static fn (CustomSection $section): string => mb_strtolower(trim($section->title->resolve($language))),
                $sections,
            );
            foreach ($document->customSections as $section) {
                $title = mb_strtolower(trim($section->title->resolve($language)));
                if ($title !== '' && in_array($title, $existingTitles, true)) {
                    continue;
                }
                $sections[] = $section;
            }
            $customSections = $sections;
        }

        return new CvDocument(
            schemaVersion: $document->schemaVersion,
            exportLanguage: $document->exportLanguage,
            personal: $personal,
            summary: $mergeText($document->summary, $existing->summary),
            experience: $mergeByIdOrIndex(
                $document->experience,
                $existing->experience,
                static fn (ExperienceEntry $cur, ExperienceEntry $prev): ExperienceEntry => new ExperienceEntry(
                    company: $mergeText($cur->company, $prev->company),
                    title: $mergeText($cur->title, $prev->title),
                    location: $mergeText($cur->location, $prev->location),
                    startDate: $cur->startDate,
                    endDate: $cur->endDate,
                    isCurrent: $cur->isCurrent,
                    bullets: $mergeTexts($cur->bullets, $prev->bullets),
                    narrative: $mergeText($cur->narrative, $prev->narrative),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            education: $mergeByIdOrIndex(
                $document->education,
                $existing->education,
                static fn (EducationEntry $cur, EducationEntry $prev): EducationEntry => new EducationEntry(
                    institution: $mergeText($cur->institution, $prev->institution),
                    degree: $mergeText($cur->degree, $prev->degree),
                    field: $mergeText($cur->field, $prev->field),
                    startDate: $cur->startDate,
                    endDate: $cur->endDate,
                    isCurrent: $cur->isCurrent,
                    narrative: $mergeText($cur->narrative, $prev->narrative),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            skills: $mergeByIdOrIndex(
                $document->skills,
                $existing->skills,
                static fn (Skill $cur, Skill $prev): Skill => new Skill(
                    name: $mergeText($cur->name, $prev->name),
                    level: $mergeText($cur->level, $prev->level),
                    category: $mergeText($cur->category, $prev->category),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            languages: $mergeByIdOrIndex(
                $document->languages,
                $existing->languages,
                static fn (LanguageSkill $cur, LanguageSkill $prev): LanguageSkill => new LanguageSkill(
                    name: $mergeText($cur->name, $prev->name),
                    level: $mergeText($cur->level, $prev->level),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            certifications: $mergeByIdOrIndex(
                $document->certifications,
                $existing->certifications,
                static fn (Certification $cur, Certification $prev): Certification => new Certification(
                    name: $mergeText($cur->name, $prev->name),
                    issuer: $mergeText($cur->issuer, $prev->issuer),
                    date: $cur->date,
                    expiryDate: $cur->expiryDate,
                    narrative: $mergeText($cur->narrative, $prev->narrative),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            projects: $mergeByIdOrIndex(
                $document->projects,
                $existing->projects,
                static fn (Project $cur, Project $prev): Project => new Project(
                    name: $mergeText($cur->name, $prev->name),
                    role: $mergeText($cur->role, $prev->role),
                    url: $cur->url,
                    description: $mergeText($cur->description, $prev->description),
                    bullets: $mergeTexts($cur->bullets, $prev->bullets),
                    id: $cur->id ?? $prev->id,
                ),
            ),
            customSections: $customSections,
        );
    }

    private function sanitizeUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            return '';
        }

        $decoded = json_decode($encoded, true);

        return is_string($decoded) ? $decoded : '';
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
