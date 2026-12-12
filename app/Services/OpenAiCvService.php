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
use App\Services\Ai\Schemas\JobMatchAdviceSchema;
use App\Services\Ai\Schemas\OperationSchemas;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

class OpenAiCvService implements CvAiProvider
{
    public function isConfigured(): bool
    {
        return filled(config('services.openai.api_key'));
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
    {
        $fallback = app(GeminiCvService::class);
        // System prefix is static (cacheable); all per-request values stay in the user message.
        $systemPrompt = (new AnalysisAdviceSystemPrompt)->build();
        $userPrompt = AnalysisAdviceSystemPrompt::userMessage($score, $resumeText, $jobTitle, $jobDescription);

        return AnalysisAdviceSystemPrompt::attemptWithTruncationRecovery(
            provider: 'openai',
            model: (string) config('services.openai.model'),
            userPrompt: $userPrompt,
            requestWithUserPrompt: fn (string $prompt): array => $this->requestJson(
                'analysis_advice',
                $systemPrompt,
                $prompt,
            ),
            fallback: $fallback->isConfigured()
                ? fn (): array => $fallback->analysisAdvice($score, $resumeText, $jobTitle, $jobDescription)
                : null,
            fallbackWarning: 'OpenAI analysisAdvice failed, falling back to Gemini',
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
        $fallback = app(GeminiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'generate_cv',
                GenerateCvPrompt::systemPrompt(),
                GenerateCvPrompt::userPrompt($data),
            ), 'OpenAI'),
            $fallback->isConfigured()
                ? fn (): array => $fallback->generateCv($data)
                : null,
            'OpenAI generateCv failed, falling back to Gemini',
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
        $fallback = app(GeminiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'enhance_from_analysis',
                EnhanceFromAnalysisPrompt::systemPrompt(),
                EnhanceFromAnalysisPrompt::userPrompt($data),
            ), 'OpenAI'),
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceFromAnalysis($data)
                : null,
            'OpenAI enhanceFromAnalysis failed, falling back to Gemini',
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
        $fallback = app(GeminiCvService::class);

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
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceCvField($field, $draft, $jobTitle, $language)
                : null,
            'OpenAI enhanceCvField failed, falling back to Gemini',
        );
    }

    public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
    {
        $fallback = app(GeminiCvService::class);

        return AiProviderFallback::attempt(
            function () use ($jobTitle, $jobDescription, $language): array {
                $languageName = $language === 'en' ? 'English' : 'Arabic';

                return $this->requestJson(
                    'enhance_job_description',
                    'You improve job descriptions for ATS-focused CV tailoring. Return only valid JSON. Do not invent a company, salary, dates, or location. Keep the description useful for matching a CV to the role.',
                    "Enhance or complete this job description in {$languageName}.\n\nTarget job title: {$jobTitle}\n\nCurrent job description:\n".mb_substr((string) $jobDescription, 0, 4000)."\n\nReturn JSON with keys: enhanced_description string, suggested_keywords array of strings, responsibilities array of strings, requirements array of strings."
                );
            },
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceJobDescription($jobTitle, $jobDescription, $language)
                : null,
            'OpenAI enhanceJobDescription failed, falling back to Gemini',
        );
    }

    public function classifyDocument(string $text): array
    {
        $fallback = app(GeminiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => $this->requestJson(
                'classify_document',
                'You are a strict document auditor for an ATS CV analysis platform. Return only valid JSON. Determine whether the provided document is a genuine Curriculum Vitae (CV) / Resume or NOT a CV (e.g. bank transfer receipt, invoice, bill, payment slip, certificate of attendance, contract, academic transcript, ID card, random text, poetry, recipe, code snippet).',
                "Determine if this document is a resume or not:\n\n".mb_substr($text, 0, 3000)."\n\nReturn JSON with keys: is_resume boolean, document_type string (one of: resume, bank_receipt, invoice, certificate, contract, id_document, academic_transcript, other_non_resume), confidence number, reason_ar string, reason_en string."
            ),
            $fallback->isConfigured()
                ? fn (): array => $fallback->classifyDocument($text)
                : null,
            'OpenAI classifyDocument failed, falling back to Gemini',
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
        $fallback = app(GeminiCvService::class);

        return AiProviderFallback::attempt(
            function () use ($cvSnapshot, $jobDescription, $language): array {
                $raw = $this->requestJson(
                    JobMatchAdviceSchema::NAME,
                    (new JobMatchSystemPrompt)->build($language),
                    JobMatchSystemPrompt::buildUserPrompt($cvSnapshot, $jobDescription, $language),
                );

                return JobMatchResultGuard::enforceProviderOutput($raw, $cvSnapshot, $jobDescription, 'OpenAI');
            },
            $fallback->isConfigured()
                ? fn (): array => $fallback->jobMatchAdvice($cvSnapshot, $jobDescription, $language)
                : null,
            'OpenAI jobMatchAdvice failed, falling back to Gemini',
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
        $model = (string) config('services.openai.model');
        $startedAt = hrtime(true);

        $attemptTimeout = (int) config('services.openai.timeout', 30);
        $response = AiHttpRetry::configure(
            Http::withToken(config('services.openai.api_key'))
                ->acceptJson()
                ->connectTimeout(config('services.openai.connect_timeout', 5))
                ->timeout($attemptTimeout),
            AiTimeouts::HTTP_BUDGET_SECONDS,
            $attemptTimeout,
        )
            ->post(rtrim(config('services.openai.base_url'), '/').'/chat/completions', [
                'model' => $model,
                'temperature' => 0.2,
                'max_tokens' => OperationSchemas::maxTokens($operation),
                'response_format' => OperationSchemas::responseFormat($operation),
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ])
            ->throw()
            ->json();

        $durationMs = (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000));
        $response = is_array($response) ? $response : [];

        $this->logAiCall(
            operation: $operation,
            model: $model,
            response: $response,
            durationMs: $durationMs,
        );

        AiOutputTruncation::throwIfTruncated(
            $operation,
            $model,
            data_get($response, 'choices.0.finish_reason'),
        );

        $refusal = data_get($response, 'choices.0.message.refusal');
        if (is_string($refusal) && $refusal !== '') {
            throw new AiRefusalException($refusal);
        }

        $content = data_get($response, 'choices.0.message.content');
        $decoded = is_string($content) ? json_decode($content, true) : null;

        if (! is_array($decoded)) {
            // Defensive fallback: with strict Structured Outputs this should be unreachable.
            // A hit here likely means an OpenAI API contract change.
            // Privacy: never add the prompt or response content to this context.
            Log::warning('OpenAI structured output returned non-JSON content despite schema', [
                'operation' => $operation,
                'model' => $model,
                'finish_reason' => data_get($response, 'choices.0.finish_reason'),
                'content_type' => get_debug_type($content),
            ]);

            throw new UnexpectedValueException('OpenAI returned a non-JSON response.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function logAiCall(string $operation, string $model, array $response, int $durationMs): void
    {
        AiCallContext::record('openai', $model);

        try {
            AiCallLog::create([
                'provider' => 'openai',
                'model' => $model,
                'operation' => $operation,
                'input_tokens' => (int) data_get($response, 'usage.prompt_tokens', 0),
                'output_tokens' => (int) data_get($response, 'usage.completion_tokens', 0),
                'cached_tokens' => (int) data_get($response, 'usage.prompt_tokens_details.cached_tokens', 0),
                'duration_ms' => $durationMs,
                'was_response_cache_hit' => false,
                'user_id' => Auth::id(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
