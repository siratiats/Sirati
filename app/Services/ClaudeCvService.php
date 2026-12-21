<?php

namespace App\Services;

use App\Contracts\CvAiProvider;
use App\Exceptions\AiRefusalException;
use App\Models\AiCallLog;
use App\Services\Ai\AiCallContext;
use App\Services\Ai\AiHttpRetry;
use App\Services\Ai\AiOutputTruncation;
use App\Services\Ai\AiProviderFallback;
use App\Services\Ai\AiTimeouts;
use App\Services\Ai\EnhanceCvFieldResultGuard;
use App\Services\Ai\GenerateCvResultGuard;
use App\Services\Ai\JobMatchResultGuard;
use App\Services\Ai\Prompts\AnalysisAdviceSystemPrompt;
use App\Services\Ai\Prompts\EnhanceCvFieldSystemPrompt;
use App\Services\Ai\Prompts\EnhanceFromAnalysisPrompt;
use App\Services\Ai\Prompts\GenerateCvPrompt;
use App\Services\Ai\Prompts\JobMatchSystemPrompt;
use App\Services\Ai\Schemas\AnalysisAdviceSchema;
use App\Services\Ai\Schemas\JobMatchAdviceSchema;
use App\Services\Ai\Schemas\OperationSchemas;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * Anthropic Messages API driver for CvAiProvider.
 *
 * Experimental bake-off only — production default remains OpenAI unless
 * CV_AI_PROVIDER=claude is set deliberately after a clear quality win.
 */
class ClaudeCvService implements CvAiProvider
{
    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.api_key'));
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    private function geminiFallback(): ?GeminiCvService
    {
        if (! (bool) config('services.cv_ai.claude_gemini_fallback', true)) {
            return null;
        }

        $fallback = app(GeminiCvService::class);

        return $fallback->isConfigured() ? $fallback : null;
    }

    public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
    {
        $fallback = $this->geminiFallback();
        $systemPrompt = (new AnalysisAdviceSystemPrompt)->build();
        $userPrompt = AnalysisAdviceSystemPrompt::userMessage($score, $resumeText, $jobTitle, $jobDescription);

        return AnalysisAdviceSystemPrompt::attemptWithTruncationRecovery(
            provider: 'anthropic',
            model: (string) config('services.anthropic.model'),
            userPrompt: $userPrompt,
            requestWithUserPrompt: fn (string $prompt): array => $this->requestJson(
                'analysis_advice',
                $systemPrompt,
                $prompt,
            ),
            fallback: $fallback !== null
                ? fn (): array => $fallback->analysisAdvice($score, $resumeText, $jobTitle, $jobDescription)
                : null,
            fallbackWarning: 'Claude analysisAdvice failed, falling back to Gemini',
        );
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function generateCv(array $data): array
    {
        $fallback = $this->geminiFallback();

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'generate_cv',
                GenerateCvPrompt::systemPrompt(),
                GenerateCvPrompt::userPrompt($data),
            ), 'Claude'),
            $fallback !== null
                ? fn (): array => $fallback->generateCv($data)
                : null,
            'Claude generateCv failed, falling back to Gemini',
        );
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function enhanceFromAnalysis(array $data): array
    {
        $fallback = $this->geminiFallback();

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'enhance_from_analysis',
                EnhanceFromAnalysisPrompt::systemPrompt(),
                EnhanceFromAnalysisPrompt::userPrompt($data),
            ), 'Claude'),
            $fallback !== null
                ? fn (): array => $fallback->enhanceFromAnalysis($data)
                : null,
            'Claude enhanceFromAnalysis failed, falling back to Gemini',
        );
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function enhanceCvField(string $field, string $draft, string $jobTitle, string $language): array
    {
        $fallback = $this->geminiFallback();

        return AiProviderFallback::attempt(
            function () use ($field, $draft, $jobTitle, $language): array {
                $languageName = $language === 'en' ? 'English' : 'Arabic';
                $result = $this->requestJson(
                    'enhance_cv_field',
                    EnhanceCvFieldSystemPrompt::for($field, $language),
                    "Rewrite the {$field} CV field in {$languageName} for the target role. Keep every fact grounded in the draft.\n\nTarget job title: {$jobTitle}\n\nDraft:\n".mb_substr($draft, 0, 12000)."\n\nReturn enhanced_text, changes_made, missing_facts, ats_keywords_added, and unverified_claims. Return unverified_claims as an empty array; server-side validation populates it.",
                );

                return (new EnhanceCvFieldResultGuard)->enforce($result, $draft, $language);
            },
            $fallback !== null
                ? fn (): array => $fallback->enhanceCvField($field, $draft, $jobTitle, $language)
                : null,
            'Claude enhanceCvField failed, falling back to Gemini',
        );
    }

    public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
    {
        $fallback = $this->geminiFallback();

        return AiProviderFallback::attempt(
            function () use ($jobTitle, $jobDescription, $language): array {
                $languageName = $language === 'en' ? 'English' : 'Arabic';

                return $this->requestJson(
                    'enhance_job_description',
                    'You improve job descriptions for ATS-focused CV tailoring. Return only valid JSON. Do not invent a company, salary, dates, or location. Keep the description useful for matching a CV to the role.',
                    "Enhance or complete this job description in {$languageName}.\n\nTarget job title: {$jobTitle}\n\nCurrent job description:\n".mb_substr((string) $jobDescription, 0, 4000)."\n\nReturn JSON with keys: enhanced_description string, suggested_keywords array of strings, responsibilities array of strings, requirements array of strings."
                );
            },
            $fallback !== null
                ? fn (): array => $fallback->enhanceJobDescription($jobTitle, $jobDescription, $language)
                : null,
            'Claude enhanceJobDescription failed, falling back to Gemini',
        );
    }

    public function classifyDocument(string $text): array
    {
        $fallback = $this->geminiFallback();

        return AiProviderFallback::attempt(
            fn (): array => $this->requestJson(
                'classify_document',
                'You are a strict document auditor for an ATS CV analysis platform. Return only valid JSON. Determine whether the provided document is a genuine Curriculum Vitae (CV) / Resume or NOT a CV (e.g. bank transfer receipt, invoice, bill, payment slip, certificate of attendance, contract, academic transcript, ID card, random text, poetry, recipe, code snippet).',
                "Determine if this document is a resume or not:\n\n".mb_substr($text, 0, 3000)."\n\nReturn JSON with keys: is_resume boolean, document_type string (one of: resume, bank_receipt, invoice, certificate, contract, id_document, academic_transcript, other_non_resume), confidence number, reason_ar string, reason_en string."
            ),
            $fallback !== null
                ? fn (): array => $fallback->classifyDocument($text)
                : null,
            'Claude classifyDocument failed, falling back to Gemini',
        );
    }

    /**
     * @param  array<string, mixed>  $cvSnapshot
     *
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function jobMatchAdvice(array $cvSnapshot, string $jobDescription, string $language): array
    {
        $fallback = $this->geminiFallback();

        return AiProviderFallback::attempt(
            function () use ($cvSnapshot, $jobDescription, $language): array {
                $raw = $this->requestJson(
                    JobMatchAdviceSchema::NAME,
                    (new JobMatchSystemPrompt)->build($language),
                    JobMatchSystemPrompt::buildUserPrompt($cvSnapshot, $jobDescription, $language),
                );

                return JobMatchResultGuard::enforceProviderOutput($raw, $cvSnapshot, $jobDescription, 'Claude');
            },
            $fallback !== null
                ? fn (): array => $fallback->jobMatchAdvice($cvSnapshot, $jobDescription, $language)
                : null,
            'Claude jobMatchAdvice failed, falling back to Gemini',
        );
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    private function requestJson(string $operation, string $systemPrompt, string $userPrompt): array
    {
        $model = (string) config('services.anthropic.model');
        $startedAt = hrtime(true);

        $attemptTimeout = AiTimeouts::anthropicAttemptSeconds($operation);
        try {
            $response = AiHttpRetry::configure(
                Http::withHeaders([
                    'x-api-key' => (string) config('services.anthropic.api_key'),
                    'anthropic-version' => (string) config('services.anthropic.version', '2023-06-01'),
                    'content-type' => 'application/json',
                ])
                    ->acceptJson()
                    ->connectTimeout(config('services.anthropic.connect_timeout', 5))
                    ->timeout($attemptTimeout),
                AiTimeouts::anthropicBudgetSeconds($operation),
                $attemptTimeout,
            )
                ->post(rtrim((string) config('services.anthropic.base_url'), '/').'/messages', [
                    'model' => $model,
                    'max_tokens' => OperationSchemas::maxTokens($operation),
                    'system' => in_array($operation, [JobMatchAdviceSchema::NAME, AnalysisAdviceSchema::NAME], true)
                        ? [['type' => 'text', 'text' => $systemPrompt, 'cache_control' => ['type' => 'ephemeral']]]
                        : $systemPrompt,
                    'messages' => [
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                    'output_config' => OperationSchemas::anthropicOutputConfig($operation),
                ])
                ->throw()
                ->json();
        } catch (ConnectionException|RequestException $e) {
            // Failed calls write no AiCallLog row; without this line a timeout
            // is invisible in latency numbers.
            Log::warning('Claude call failed', [
                'operation' => $operation,
                'model' => $model,
                'duration_ms' => (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000)),
                'attempt_timeout_s' => $attemptTimeout,
                'status' => $e instanceof RequestException ? $e->response?->status() : null,
                'error' => $e::class,
            ]);

            throw $e;
        }

        $durationMs = (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000));
        $response = is_array($response) ? $response : [];

        $this->logAiCall(
            operation: $operation,
            model: $model,
            response: $response,
            durationMs: $durationMs,
        );

        $stopReason = data_get($response, 'stop_reason');

        if ($stopReason === 'refusal') {
            $refusalText = $this->extractText($response) ?: 'Claude refused to answer.';
            throw new AiRefusalException($refusalText);
        }

        AiOutputTruncation::throwIfTruncated($operation, $model, $stopReason);

        $content = $this->extractText($response);
        $decoded = is_string($content) ? json_decode($content, true) : null;

        if (! is_array($decoded)) {
            // Privacy: never add the prompt or response content to this context.
            Log::warning('Claude structured output returned non-JSON content despite schema', [
                'operation' => $operation,
                'model' => $model,
                'stop_reason' => $stopReason,
                'content_type' => get_debug_type($content),
            ]);

            throw new UnexpectedValueException('Claude returned a non-JSON response.');
        }

        return $decoded;
    }

    private function extractText(array $response): ?string
    {
        $content = data_get($response, 'content');
        if (! is_array($content)) {
            return null;
        }

        foreach ($content as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                return $block['text'];
            }
            // Some structured responses may omit type but still carry text.
            if (is_string($block['text'] ?? null)) {
                return $block['text'];
            }
        }

        return is_string(data_get($response, 'content.0.text'))
            ? (string) data_get($response, 'content.0.text')
            : null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function logAiCall(string $operation, string $model, array $response, int $durationMs): void
    {
        AiCallContext::record('anthropic', $model);

        if ($operation === JobMatchAdviceSchema::NAME) {
            // Allowlist usage metadata only: prompts and response text may contain PII.
            Log::info('Claude Job Match usage', [
                'provider' => 'anthropic',
                'model' => $model,
                'operation' => $operation,
                'duration_ms' => $durationMs,
                'input_tokens' => (int) data_get($response, 'usage.input_tokens', 0),
                'output_tokens' => (int) data_get($response, 'usage.output_tokens', 0),
                'cache_creation_input_tokens' => (int) data_get($response, 'usage.cache_creation_input_tokens', 0),
                'cache_read_input_tokens' => (int) data_get($response, 'usage.cache_read_input_tokens', 0),
            ]);
        }

        try {
            AiCallLog::create([
                'provider' => 'anthropic',
                'model' => $model,
                'operation' => $operation,
                // Anthropic's usage.input_tokens excludes cached tokens; store the total prompt
                // so input_tokens includes cached_tokens like every other provider.
                'input_tokens' => (int) data_get($response, 'usage.input_tokens', 0)
                    + (int) data_get($response, 'usage.cache_creation_input_tokens', 0)
                    + (int) data_get($response, 'usage.cache_read_input_tokens', 0),
                'output_tokens' => (int) data_get($response, 'usage.output_tokens', 0),
                'cached_tokens' => (int) data_get($response, 'usage.cache_read_input_tokens', 0),
                'duration_ms' => $durationMs,
                'was_response_cache_hit' => false,
                'user_id' => Auth::id(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
