<?php

namespace App\Services\Pdf;

use App\Models\AiCallLog;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiPdfExtractor
{
    private const REFUSAL_FINISH_REASONS = [
        'SAFETY',
        'RECITATION',
        'PROHIBITED_CONTENT',
        'BLOCKLIST',
        'SPII',
    ];

    public function extract(string $path): ?string
    {
        if (! config('services.pdf.gemini_fallback_enabled', true)) {
            return null;
        }

        $apiKey = trim((string) config('gemini.api_key'));
        if ($apiKey === '') {
            return null;
        }

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $maxBytes = (int) config('services.pdf.gemini_max_bytes', 6 * 1024 * 1024);
        $size = @filesize($path);
        if ($size === false || $size <= 0 || $size > $maxBytes) {
            return null;
        }

        if (! $this->consumeDailyBudget()) {
            return null;
        }

        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        $configuredModel = trim((string) config('gemini.model', 'gemini-2.5-flash'));
        $model = $configuredModel !== '' ? $configuredModel : 'gemini-2.5-flash';
        $configuredBase = trim((string) config('gemini.base_url', ''));
        $baseUrl = rtrim($configuredBase !== '' ? $configuredBase : 'https://generativelanguage.googleapis.com/v1beta', '/');
        $endpoint = "{$baseUrl}/models/{$model}:generateContent";

        $connectTimeout = max(1, (int) config('gemini.connect_timeout', 5));
        $timeout = max(1, (int) config('services.pdf.gemini_timeout', 30));
        $startedAt = hrtime(true);

        try {
            $rawResponse = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ])
                ->acceptJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($endpoint, [
                    'systemInstruction' => [
                        'parts' => [[
                            'text' => 'Extract all readable text from the attached PDF CV/resume verbatim in its original reading order and language (Arabic and/or English). Preserve headings, dates, contact details, bullet points, and skills. Do not summarize, translate, comment, or invent text. If no readable text exists, return an empty string.',
                        ]],
                    ],
                    'contents' => [[
                        'role' => 'user',
                        'parts' => [
                            [
                                'inline_data' => [
                                    'mime_type' => 'application/pdf',
                                    'data' => base64_encode($bytes),
                                ],
                            ],
                            [
                                'text' => 'Extract all text from this PDF verbatim.',
                            ],
                        ],
                    ]],
                    'generationConfig' => [
                        'temperature' => 0.0,
                        'maxOutputTokens' => 8192,
                        'thinkingConfig' => ['thinkingBudget' => 0],
                    ],
                ])
                ->throw()
                ->json();
        } catch (Throwable $e) {
            Log::warning('Gemini PDF extraction failed', [
                'model' => $model,
                'status' => $e instanceof RequestException ? $e->response?->status() : null,
                'error' => $e::class,
            ]);

            return null;
        }

        $durationMs = (int) max(0, round((hrtime(true) - $startedAt) / 1_000_000));
        $response = is_array($rawResponse) ? $rawResponse : [];

        $this->logAiCall($model, $response, $durationMs);

        $finishReason = strtoupper((string) data_get($response, 'candidates.0.finishReason', ''));
        if (in_array($finishReason, self::REFUSAL_FINISH_REASONS, true)) {
            Log::warning('Gemini PDF extraction refused', [
                'model' => $model,
                'finish_reason' => $finishReason,
            ]);

            return null;
        }

        if ($finishReason === 'MAX_TOKENS') {
            Log::warning('Gemini PDF extraction truncated at MAX_TOKENS', [
                'model' => $model,
            ]);
        }

        $parts = data_get($response, 'candidates.0.content.parts', []);
        if (! is_array($parts)) {
            return null;
        }

        $chunks = [];
        foreach ($parts as $part) {
            if (! empty($part['thought'])) {
                continue;
            }
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $chunks[] = $part['text'];
            }
        }

        $text = trim(implode('', $chunks));

        return $text !== '' ? $text : null;
    }

    private function consumeDailyBudget(): bool
    {
        $limit = config('services.pdf.gemini_daily_limit');
        if (! is_int($limit) || $limit <= 0) {
            Log::warning('Gemini PDF extraction disabled: invalid daily limit configuration', [
                'configuration' => 'PDF_GEMINI_DAILY_LIMIT',
            ]);

            return false;
        }

        $key = 'gemini_pdf:daily:'.now()->toDateString();

        try {
            Cache::add($key, 0, now()->endOfDay()->addHour());
            $rawCount = Cache::increment($key);
        } catch (Throwable $e) {
            Log::warning('Gemini PDF extraction daily budget check failed; failing closed', [
                'error' => $e::class,
            ]);

            return false;
        }

        if (! is_int($rawCount) || $rawCount <= 0) {
            Log::warning('Gemini PDF extraction daily budget returned invalid counter; failing closed', [
                'counter_type' => get_debug_type($rawCount),
            ]);

            return false;
        }

        if ($rawCount > $limit) {
            Log::warning('Gemini PDF extraction daily limit reached', [
                'limit' => $limit,
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function logAiCall(string $model, array $response, int $durationMs): void
    {
        try {
            AiCallLog::create([
                'provider' => 'gemini',
                'model' => $model,
                'operation' => 'pdf_extract',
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
