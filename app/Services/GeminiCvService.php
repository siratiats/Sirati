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

/**
 * Google Gemini driver for CvAiProvider (primary when CV_AI_PROVIDER=gemini,
 * and automatic fallback when Claude runs out of credit or errors).
 *
 * Supports both AI Studio keys (AIza...) and Vertex AI Express keys (AQ....).
 */
class GeminiCvService implements CvAiProvider
{
    public const GENERATE_TIMEOUT = 75;

    public function isConfigured(): bool
    {
        return filled(config('gemini.api_key'));
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
    {
        $fallback = app(OpenAiCvService::class);
        $systemPrompt = (new AnalysisAdviceSystemPrompt)->build();
        $userPrompt = AnalysisAdviceSystemPrompt::userMessage($score, $resumeText, $jobTitle, $jobDescription);
        $timeout = (int) config('gemini.generate_timeout', self::GENERATE_TIMEOUT);

        return AnalysisAdviceSystemPrompt::attemptWithTruncationRecovery(
            provider: 'gemini',
            model: trim((string) config('gemini.model', 'gemini-2.5-flash')),
            userPrompt: $userPrompt,
            requestWithUserPrompt: fn (string $prompt): array => $this->requestJson(
                'analysis_advice',
                $systemPrompt,
                $prompt,
                $timeout,
            ),
            fallback: $fallback->isConfigured()
                ? fn (): array => $fallback->analysisAdvice($score, $resumeText, $jobTitle, $jobDescription)
                : null,
            fallbackWarning: 'Gemini analysisAdvice failed, falling back to OpenAI',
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
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'generate_cv',
                GenerateCvPrompt::systemPrompt(),
                GenerateCvPrompt::userPrompt($data),
                (int) config('gemini.generate_timeout', self::GENERATE_TIMEOUT),
            ), 'Gemini'),
            $fallback->isConfigured()
                ? fn (): array => $fallback->generateCv($data)
                : null,
            'Gemini generateCv failed, falling back to OpenAI',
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
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'enhance_from_analysis',
                EnhanceFromAnalysisPrompt::systemPrompt(),
                EnhanceFromAnalysisPrompt::userPrompt($data),
                (int) config('gemini.generate_timeout', self::GENERATE_TIMEOUT),
            ), 'Gemini'),
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceFromAnalysis($data)
                : null,
            'Gemini enhanceFromAnalysis failed, falling back to OpenAI',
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
        $languageName = $language === 'en' ? 'English' : 'Arabic';
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            function () use ($field, $draft, $jobTitle, $language, $languageName): array {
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
            'Gemini enhanceCvField failed, falling back to OpenAI',
        );
    }

    public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
    {
        $languageName = $language === 'en' ? 'English' : 'Arabic';
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => $this->requestJson(
                'enhance_job_description',
                'You improve job descriptions for ATS-focused CV tailoring. Return only valid JSON. Do not invent a company, salary, dates, or location. Keep the description useful for matching a CV to the role.',
                "Enhance or complete this job description in {$languageName}.\n\nTarget job title: {$jobTitle}\n\nCurrent job description:\n".mb_substr((string) $jobDescription, 0, 4000)."\n\nReturn JSON with keys: enhanced_description string, suggested_keywords array of strings, responsibilities array of strings, requirements array of strings.",
            ),
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceJobDescription($jobTitle, $jobDescription, $language)
                : null,
            'Gemini enhanceJobDescription failed, falling back to OpenAI',
        );
    }

    public function classifyDocument(string $text): array
    {
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => $this->requestJson(
                'classify_document',
                'You are a strict document auditor for an ATS CV analysis platform. Return only valid JSON. Determine whether the provided document is a genuine Curriculum Vitae (CV) / Resume or NOT a CV (e.g. bank transfer receipt, invoice, bill, payment slip, certificate of attendance, contract, academic transcript, ID card, random text, poetry, recipe, code snippet).',
                "Determine if this document is a resume or not:\n\n".mb_substr($text, 0, 3000)."\n\nReturn JSON with keys: is_resume boolean, document_type string (one of: resume, bank_receipt, invoice, certificate, contract, id_document, academic_transcript, other_non_resume), confidence number, reason_ar string, reason_en string.",
                12,
            ),
            $fallback->isConfigured()
                ? fn (): array => $fallback->classifyDocument($text)
                : null,
            'Gemini classifyDocument failed, falling back to OpenAI',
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
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            function () use ($cvSnapshot, $jobDescription, $language): array {
                $raw = $this->requestJson(
                    JobMatchAdviceSchema::NAME,
                    (new JobMatchSystemPrompt)->build($language),
                    JobMatchSystemPrompt::buildUserPrompt($cvSnapshot, $jobDescription, $language),
                    (int) config('gemini.generate_timeout', self::GENERATE_TIMEOUT),
                );

                return JobMatchResultGuard::enforceProviderOutput($raw, $cvSnapshot, $jobDescription, 'Gemini');
            },
            $fallback->isConfigured()
                ? fn (): array => $fallback->jobMatchAdvice($cvSnapshot, $jobDescription, $language)
                : null,
            'Gemini jobMatchAdvice failed, falling back to OpenAI',
        );
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    private function requestJson(string $operation, string $systemPrompt, string $userPrompt, ?int $timeout = null): array
    {
        $apiKey = trim((string) config('gemini.api_key'));
        $model = trim((string) config('gemini.model', 'gemini-2.5-flash'));
        $configuredBase = trim((string) config('gemini.base_url', ''));
        $baseUrl = rtrim($configuredBase !== '' ? $configuredBase : 'https://generativelanguage.googleapis.com/v1beta', '/');
        $endpoint = "{$baseUrl}/models/{$model}:generateContent";

        $attemptTimeout = $timeout ?? (int) config('gemini.timeout', 45);
        $startedAt = hrtime(true);

        $schema = OperationSchemas::responseFormat($operation)['json_schema']['schema'] ?? null;
        $generationConfig = [
            'temperature' => 0.2,
            'maxOutputTokens' => OperationSchemas::maxTokens($operation),
            'responseMimeType' => 'application/json',
        ];
        if (is_array($schema)) {
            $generationConfig['responseJsonSchema'] = $schema;
        }
        if ($operation === 'classify_document' && str_contains(strtolower($model), 'gemini-2.5-flash')) {
            $generationConfig['thinkingConfig'] = ['thinkingBudget' => 0];
        }

        try {
            $response = AiHttpRetry::configure(
                Http::withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                    ->acceptJson()
                    ->connectTimeout((int) config('gemini.connect_timeout', 5))
                    ->timeout($attemptTimeout),
                AiTimeouts::FALLBACK_BUDGET_SECONDS,
                $attemptTimeout,
            )
                ->post($endpoint, [
                    'systemInstruction' => [
                        'parts' => [['text' => $systemPrompt]],
                    ],
                    'contents' => [
                        ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
                    ],
                    'generationConfig' => $generationConfig,
                ])
                ->throw()
                ->json();
        } catch (ConnectionException|RequestException $e) {
            Log::warning('Gemini CV call failed', [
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

        $finishReason = strtoupper((string) data_get($response, 'candidates.0.finishReason', ''));
        if (in_array($finishReason, ['SAFETY', 'RECITATION', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII'], true)) {
            throw new AiRefusalException('Gemini refused to answer.');
        }

        if ($finishReason === 'MAX_TOKENS') {
            AiOutputTruncation::throwIfTruncated($operation, $model, 'max_tokens');
        }

        $parts = data_get($response, 'candidates.0.content.parts');
        $content = null;
        if (is_array($parts)) {
            $textChunks = [];
            foreach ($parts as $part) {
                if (! is_array($part) || ! empty($part['thought'])) {
                    continue;
                }
                if (isset($part['text']) && is_string($part['text'])) {
                    $textChunks[] = $part['text'];
                }
            }
            if ($textChunks !== []) {
                $content = implode('', $textChunks);
            }
        }
        $decoded = is_string($content) ? $this->decodeJson($content) : null;

        if (! is_array($decoded)) {
            Log::warning('Gemini structured output returned non-JSON content', [
                'operation' => $operation,
                'model' => $model,
                'finish_reason' => $finishReason,
                'content_type' => get_debug_type($content),
            ]);

            throw new UnexpectedValueException('Gemini returned a non-JSON response.');
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $raw): ?array
    {
        $trimmed = trim($raw);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $m)) {
            $trimmed = trim($m[1]);
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function logAiCall(string $operation, string $model, array $response, int $durationMs): void
    {
        AiCallContext::record('gemini', $model);

        try {
            AiCallLog::create([
                'provider' => 'gemini',
                'model' => $model,
                'operation' => $operation,
                'input_tokens' => (int) data_get($response, 'usageMetadata.promptTokenCount', 0),
                'output_tokens' => (int) data_get($response, 'usageMetadata.candidatesTokenCount', 0),
                'cached_tokens' => (int) data_get($response, 'usageMetadata.cachedContentTokenCount', 0),
                'duration_ms' => $durationMs,
                'was_response_cache_hit' => false,
                'user_id' => Auth::id(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
