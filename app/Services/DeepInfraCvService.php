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

class DeepInfraCvService implements CvAiProvider
{
    public function isConfigured(): bool
    {
        return filled(config('services.deepinfra.api_key'));
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    public function analysisAdvice(array $score, string $resumeText, string $jobTitle, ?string $jobDescription = null): array
    {
        $model = (string) config('services.deepinfra.model_ar', config('services.deepinfra.model', 'Qwen/Qwen2.5-72B-Instruct'));
        $fallback = app(OpenAiCvService::class);
        $systemPrompt = (new AnalysisAdviceSystemPrompt)->build()."\n\nYou MUST return a valid JSON object matching the requested structure. No markdown fences, no conversational prose outside JSON.";
        $userPrompt = AnalysisAdviceSystemPrompt::userMessage($score, $resumeText, $jobTitle, $jobDescription);

        return AnalysisAdviceSystemPrompt::attemptWithTruncationRecovery(
            provider: 'deepinfra',
            model: $model,
            userPrompt: $userPrompt,
            requestWithUserPrompt: fn (string $prompt): array => $this->requestJson(
                'analysis_advice',
                $systemPrompt,
                $prompt,
                $model,
            ),
            fallback: $fallback->isConfigured()
                ? fn (): array => $fallback->analysisAdvice($score, $resumeText, $jobTitle, $jobDescription)
                : null,
            fallbackWarning: 'DeepInfra analysisAdvice failed, falling back to OpenAI',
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
        $language = strtolower((string) ($data['language'] ?? 'ar'));
        $model = $language === 'en'
            ? (string) config('services.deepinfra.model_en', 'meta-llama/Llama-3.3-70B-Instruct-Turbo')
            : (string) config('services.deepinfra.model_ar', config('services.deepinfra.model', 'Qwen/Qwen2.5-72B-Instruct'));
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'generate_cv',
                GenerateCvPrompt::systemPrompt(appendJsonObjectContract: true),
                GenerateCvPrompt::userPrompt($data),
                $model
            ), 'DeepInfra'),
            $fallback->isConfigured()
                ? fn (): array => $fallback->generateCv($data)
                : null,
            'DeepInfra generateCv failed, falling back to OpenAI',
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
        $language = strtolower((string) ($data['language'] ?? 'ar'));
        $model = $language === 'en'
            ? (string) config('services.deepinfra.model_en', 'meta-llama/Llama-3.3-70B-Instruct-Turbo')
            : (string) config('services.deepinfra.model_ar', config('services.deepinfra.model', 'Qwen/Qwen2.5-72B-Instruct'));
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => (new GenerateCvResultGuard)->enforce($this->requestJson(
                'enhance_from_analysis',
                EnhanceFromAnalysisPrompt::systemPrompt(appendJsonObjectContract: true),
                EnhanceFromAnalysisPrompt::userPrompt($data),
                $model
            ), 'DeepInfra'),
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceFromAnalysis($data)
                : null,
            'DeepInfra enhanceFromAnalysis failed, falling back to OpenAI',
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
        $model = $this->resolveFastModel($language);
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            function () use ($field, $draft, $jobTitle, $language, $languageName, $model): array {
                $result = $this->requestJson(
                    'enhance_cv_field',
                    EnhanceCvFieldSystemPrompt::for($field, $language)."\n\nYou MUST return a valid JSON object with keys: enhanced_text string, changes_made array of strings, missing_facts array of strings, ats_keywords_added array of strings, unverified_claims array.",
                    "Rewrite the {$field} CV field in {$languageName} for the target role. Keep every fact grounded in the draft.\n\nTarget job title: {$jobTitle}\n\nDraft:\n".mb_substr($draft, 0, 12000)."\n\nReturn enhanced_text, changes_made, missing_facts, ats_keywords_added, and unverified_claims. Return unverified_claims as an empty array; server-side validation populates it.",
                    $model
                );

                return (new EnhanceCvFieldResultGuard)->enforce($result, $draft, $language);
            },
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceCvField($field, $draft, $jobTitle, $language)
                : null,
            'DeepInfra enhanceCvField failed, falling back to OpenAI',
        );
    }

    public function enhanceJobDescription(string $jobTitle, ?string $jobDescription, string $language): array
    {
        $languageName = $language === 'en' ? 'English' : 'Arabic';
        $model = $this->resolveFastModel($language);
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => $this->requestJson(
                'enhance_job_description',
                "You improve job descriptions for ATS-focused CV tailoring. Return only valid JSON. Do not invent a company, salary, dates, or location. Keep the description useful for matching a CV to the role.\n\nYou MUST return a valid JSON object with keys: enhanced_description string, suggested_keywords array of strings, responsibilities array of strings, requirements array of strings.",
                "Enhance or complete this job description in {$languageName}.\n\nTarget job title: {$jobTitle}\n\nCurrent job description:\n".mb_substr((string) $jobDescription, 0, 4000)."\n\nReturn JSON with keys: enhanced_description string, suggested_keywords array of strings, responsibilities array of strings, requirements array of strings.",
                $model
            ),
            $fallback->isConfigured()
                ? fn (): array => $fallback->enhanceJobDescription($jobTitle, $jobDescription, $language)
                : null,
            'DeepInfra enhanceJobDescription failed, falling back to OpenAI',
        );
    }

    public function classifyDocument(string $text): array
    {
        $hasArabic = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $text);
        $model = $this->resolveFastModel($hasArabic ? 'ar' : 'en');
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            fn (): array => $this->normalizeClassification($this->requestJson(
                'classify_document',
                "You are a strict document auditor for an ATS CV analysis platform. Return only valid JSON. Determine whether the provided document is a genuine Curriculum Vitae (CV) / Resume or NOT a CV (e.g. bank transfer receipt, invoice, bill, payment slip, certificate of attendance, contract, academic transcript, ID card, random text, poetry, recipe, code snippet).\n\nYou MUST return a valid JSON object with keys: is_resume boolean, document_type string (one of: resume, bank_receipt, invoice, certificate, contract, id_document, academic_transcript, other_non_resume), confidence number, reason_ar string, reason_en string.",
                "Determine if this document is a resume or not:\n\n".mb_substr($text, 0, 3000)."\n\nReturn JSON with keys: is_resume boolean, document_type string, confidence number, reason_ar string, reason_en string.",
                $model
            )),
            $fallback->isConfigured()
                ? fn (): array => $fallback->classifyDocument($text)
                : null,
            'DeepInfra classifyDocument failed, falling back to OpenAI',
        );
    }

    /**
     * Open-weight models sometimes emit is_resume as a string ("false"), which is
     * truthy in PHP and would classify a bank receipt as a Resume. Coerce to a real
     * bool; an unparseable value is dropped so the caller falls back to heuristics.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function normalizeClassification(array $result): array
    {
        if (! array_key_exists('is_resume', $result)) {
            return $result;
        }

        $isResume = filter_var($result['is_resume'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($isResume === null) {
            unset($result['is_resume']);
        } else {
            $result['is_resume'] = $isResume;
        }

        return $result;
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
        $normalizedLang = strtolower(trim($language)) === 'en' ? 'en' : 'ar';
        $model = $normalizedLang === 'en'
            ? (string) config('services.deepinfra.model_en', 'meta-llama/Llama-3.3-70B-Instruct-Turbo')
            : (string) config('services.deepinfra.model_ar', config('services.deepinfra.model', 'Qwen/Qwen2.5-72B-Instruct'));
        $fallback = app(OpenAiCvService::class);

        return AiProviderFallback::attempt(
            function () use ($cvSnapshot, $jobDescription, $normalizedLang, $model): array {
                $raw = $this->requestJson(
                    JobMatchAdviceSchema::NAME,
                    (new JobMatchSystemPrompt)->build($normalizedLang)."\n\nYou MUST return a valid JSON object with keys: executive_summary string, strengths array of strings, gaps array of strings, suggestions array of objects {key, kind: replace|append_skill|append_bullet, target: {section, entry_id, field, bullet_index}, before, after, rationale, jd_terms, needs_user_fact}.",
                    JobMatchSystemPrompt::buildUserPrompt($cvSnapshot, $jobDescription, $normalizedLang),
                    $model,
                );

                return JobMatchResultGuard::enforceProviderOutput($raw, $cvSnapshot, $jobDescription, 'DeepInfra');
            },
            $fallback->isConfigured()
                ? fn (): array => $fallback->jobMatchAdvice($cvSnapshot, $jobDescription, $language)
                : null,
            'DeepInfra jobMatchAdvice failed, falling back to OpenAI',
        );
    }

    private function resolveFastModel(string $language = 'ar'): string
    {
        $lang = strtolower($language);

        if ($lang === 'en') {
            return (string) config(
                'services.deepinfra.fast_model_en',
                config('services.deepinfra.model_en', 'meta-llama/Llama-3.3-70B-Instruct-Turbo')
            );
        }

        // For Arabic, Qwen 2.5 72B is essential: Mistral Small on DeepInfra stalls and times out (>45s) on Arabic text.
        return (string) config(
            'services.deepinfra.fast_model_ar',
            config('services.deepinfra.model_ar', config('services.deepinfra.model', 'Qwen/Qwen2.5-72B-Instruct'))
        );
    }

    /**
     * @throws ConnectionException
     * @throws RequestException
     * @throws AiRefusalException
     * @throws UnexpectedValueException
     */
    private function requestJson(string $operation, string $systemPrompt, string $userPrompt, ?string $overrideModel = null): array
    {
        $model = $overrideModel ?: (string) config('services.deepinfra.model', 'Qwen/Qwen2.5-72B-Instruct');
        $startedAt = hrtime(true);

        $attemptTimeout = $this->timeoutFor($operation);
        $response = AiHttpRetry::configure(
            Http::withToken(config('services.deepinfra.api_key'))
                ->acceptJson()
                ->connectTimeout(config('services.deepinfra.connect_timeout', 5))
                ->timeout($attemptTimeout),
            AiTimeouts::FALLBACK_BUDGET_SECONDS,
            $attemptTimeout,
        )
            ->post(rtrim(config('services.deepinfra.base_url', 'https://api.deepinfra.com/v1/openai'), '/').'/chat/completions', [
                'model' => $model,
                'temperature' => 0.2,
                'max_tokens' => OperationSchemas::maxTokens($operation),
                'response_format' => ['type' => 'json_object'],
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
        $decoded = is_string($content) ? $this->cleanAndDecodeJson($content) : null;

        if (! is_array($decoded)) {
            Log::warning('DeepInfra output returned non-JSON content', [
                'operation' => $operation,
                'model' => $model,
                'content_type' => get_debug_type($content),
            ]);

            throw new UnexpectedValueException('DeepInfra returned a non-JSON response.');
        }

        return $decoded;
    }

    /**
     * Clean markdown blocks if present and decode JSON.
     */
    private function cleanAndDecodeJson(string $raw): ?array
    {
        $cleaned = trim($raw);
        if (str_starts_with($cleaned, '```json')) {
            $cleaned = substr($cleaned, 7);
        } elseif (str_starts_with($cleaned, '```')) {
            $cleaned = substr($cleaned, 3);
        }
        if (str_ends_with($cleaned, '```')) {
            $cleaned = substr($cleaned, 0, -3);
        }
        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        // Try extracting first balanced JSON object if wrapped in extra prose
        if (preg_match('/\{[\s\S]*\}/', $cleaned, $matches)) {
            $extracted = json_decode($matches[0], true);
            if (is_array($extracted)) {
                return $extracted;
            }
        }

        return null;
    }

    private function timeoutFor(string $operation): int
    {
        if (in_array($operation, ['generate_cv', 'enhance_from_analysis', 'analysis_advice', 'job_match_advice'], true)) {
            return (int) config('services.deepinfra.generate_timeout', AiTimeouts::DEEPINFRA_GENERATE_TIMEOUT);
        }

        return (int) config('services.deepinfra.timeout', 45);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function logAiCall(string $operation, string $model, array $response, int $durationMs): void
    {
        AiCallContext::record('deepinfra', $model);

        try {
            AiCallLog::create([
                'provider' => 'deepinfra',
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
