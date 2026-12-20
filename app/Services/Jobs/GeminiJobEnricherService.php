<?php

namespace App\Services\Jobs;

use App\Models\AiCallLog;
use App\Models\JobNews;
use App\Services\AtsScoringService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Hybrid Gemini-powered enricher for aggregated Saudi job listings.
 *
 * Uses a dedicated GEMINI_API_KEY / GEMINI_JOBS_API_KEY completely isolated from
 * the CV AI pipeline. Only messy/unstructured sources (Telegram channels, scraped
 * posts, or any listing with a messy/weak title) are sent to Gemini; structured
 * ATS APIs (Workable, Greenhouse, Lever, etc.) stay zero-cost.
 */
class GeminiJobEnricherService
{
    /** Structured ATS API feeds that already supply clean titles & descriptions. */
    private const STRUCTURED_SOURCES = [
        'workable',
        'greenhouse',
        'lever',
        'ashby',
        'remotive',
        'remoteok',
        'arbeitnow',
    ];

    private ?string $lastError = null;

    public function __construct(
        private readonly JobPostClassifier $classifier,
        private readonly JobTaxonomyMatcher $matcher,
        private readonly ApplyLinkExtractor $applyLinks,
    ) {}

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    public function isConfigured(): bool
    {
        if (! (bool) config('gemini_jobs.enabled', true)) {
            return false;
        }

        $key = config('gemini_jobs.api_key');

        return is_string($key) && trim($key) !== '';
    }

    /**
     * Hybrid gate: decides whether a job needs Gemini enrichment.
     */
    public function shouldEnrich(JobNews $job): bool
    {
        if ($job->ai_enriched_at !== null) {
            return false;
        }

        $title = (string) ($job->title ?? '');
        $body = (string) ($job->body ?? '');
        $externalSource = strtolower(trim((string) ($job->external_source ?? '')));

        // Any job with an invalid or messy title always benefits from enrichment.
        if (! $this->classifier->isValidTitle($title) || $this->classifier->isMessyTitle($title)) {
            return true;
        }

        // Unstructured Telegram / scraped channels are always enriched once.
        if ($externalSource !== '' && str_starts_with($externalSource, 'telegram')) {
            return true;
        }

        // Any listing still containing raw or encoded HTML needs enrichment/cleanup.
        if (preg_match('/<[a-z][^>]*>/i', $body) === 1 || preg_match('/&lt;[a-z]/i', $body) === 1) {
            return true;
        }

        // Long unstructured wall of text (>= 280 chars without Markdown headings or bullets) needs structuring.
        if (mb_strlen($body) >= 280
            && preg_match('/^#{1,4}\s+/m', $body) !== 1
            && preg_match('/^[-*•]\s+/mu', $body) !== 1) {
            return true;
        }

        // Structured ATS APIs with clean titles and structured/concise bodies skip AI completely (zero cost).
        foreach (self::STRUCTURED_SOURCES as $prefix) {
            if ($externalSource === $prefix || str_starts_with($externalSource, $prefix.'_')) {
                return false;
            }
        }

        // Unstructured RSS / sheet / unknown sources with noisy hashtags or heavy emojis.
        $hasNoise = preg_match('/#\S+.*#\S+/su', $body) === 1
            || preg_match_all('/[\x{1F300}-\x{1FAFF}]/u', $body) >= 4;

        return $hasNoise;
    }

    public function remainingDailyBudget(): int
    {
        $limit = (int) config('gemini_jobs.daily_limit', 250);
        if ($limit <= 0) {
            return 0;
        }

        $used = (int) Cache::get($this->dailyCounterKey(), 0);

        return max(0, $limit - $used);
    }

    public function hasDailyBudget(): bool
    {
        return $this->remainingDailyBudget() > 0;
    }

    /**
     * Atomically reserves one slot against the daily cap before calling Gemini.
     */
    private function reserveDailySlot(): bool
    {
        $limit = config('gemini_jobs.daily_limit');
        if (! is_int($limit) || $limit <= 0) {
            Log::warning('Gemini job enrichment disabled: invalid daily limit configuration', [
                'configuration' => 'gemini_jobs.daily_limit',
            ]);

            return false;
        }

        try {
            $key = $this->dailyCounterKey();
            Cache::add($key, 0, now()->endOfDay());
            $rawCount = Cache::increment($key);
        } catch (Throwable $e) {
            Log::warning('Gemini job enrichment daily budget check failed; failing closed', [
                'error' => $e::class,
            ]);

            return false;
        }

        if (! is_int($rawCount) || $rawCount <= 0) {
            Log::warning('Gemini job enrichment daily budget returned invalid counter; failing closed', [
                'counter_type' => get_debug_type($rawCount),
            ]);

            return false;
        }

        return $rawCount <= $limit;
    }

    /**
     * Calls Gemini with strict JSON schema to extract a clean title, readable
     * description, employer name, city, and canonical category. Returns null on
     * failure, daily budget exhaustion, or when disabled.
     *
     * @return array{is_job: bool, title: string, description: string, company: ?string, city: ?string, category: ?string}|null
     */
    public function extract(string $rawText, ?string $currentTitle = null, ?string $currentCompany = null, ?string $currentLocation = null): ?array
    {
        $this->lastError = null;
        if (! $this->isConfigured()) {
            $this->lastError = 'Gemini jobs pipeline is not configured or disabled.';

            return null;
        }

        $inputText = Str::limit(trim($rawText), 3500, '');
        if ($inputText === '') {
            $this->lastError = 'Input text is empty.';

            return null;
        }

        if (! $this->reserveDailySlot()) {
            $this->lastError = 'Daily budget cap reached.';

            return null;
        }

        $apiKey = trim((string) config('gemini_jobs.api_key'));
        $model = trim((string) config('gemini_jobs.model', 'gemini-2.5-flash-lite'));
        $configuredBase = trim((string) config('gemini_jobs.base_url', ''));
        $baseUrl = rtrim($configuredBase !== '' ? $configuredBase : 'https://generativelanguage.googleapis.com/v1beta', '/');
        $timeout = max(5, (int) config('gemini_jobs.timeout', 20));
        $connectTimeout = max(2, (int) config('gemini_jobs.connect_timeout', 5));

        $endpoint = "{$baseUrl}/models/{$model}:generateContent";

        // Never pass dirty scraped company/location strings as hints — they anchor
        // the model to noisy prefixes like "بنده للتجزئة توفر شاغر...".
        $userPrompt = "استخرج ونظّف بيانات هذه الوظيفة من نص الإعلان التالي:\n{$inputText}";

        $started = microtime(true);

        try {
            $response = Http::connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, [
                    'systemInstruction' => [
                        'parts' => [['text' => $this->systemInstruction()]],
                    ],
                    'contents' => [
                        ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
                    ],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'maxOutputTokens' => 1100,
                        'responseMimeType' => 'application/json',
                        'responseSchema' => $this->responseSchema(),
                    ],
                ]);
        } catch (Throwable $e) {
            $this->lastError = 'HTTP exception: '.$e->getMessage();
            Log::warning('Gemini job enrichment HTTP error', [
                'model' => $model,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            $apiMsg = (string) data_get($response->json(), 'error.message', Str::limit($response->body(), 240));
            $this->lastError = "HTTP {$response->status()} ({$endpoint}): {$apiMsg}";
            Log::warning('Gemini job enrichment non-2xx response', [
                'model' => $model,
                'status' => $response->status(),
            ]);

            return null;
        }

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $json = $response->json();

        // Log usage for every billed 2xx call, even if the JSON payload fails to parse below.
        $usage = is_array($json) ? ($json['usageMetadata'] ?? []) : [];
        $this->logAiCall(
            model: $model,
            durationMs: $durationMs,
            inputTokens: (int) ($usage['promptTokenCount'] ?? 0),
            outputTokens: (int) ($usage['candidatesTokenCount'] ?? 0),
        );

        $rawJson = is_array($json) ? ($json['candidates'][0]['content']['parts'][0]['text'] ?? null) : null;

        if (! is_string($rawJson) || trim($rawJson) === '') {
            return null;
        }

        $parsed = json_decode($rawJson, true);
        if (! is_array($parsed)) {
            return null;
        }

        $isJob = (bool) ($parsed['is_job'] ?? true);
        $title = trim((string) ($parsed['title'] ?? ''));
        $description = trim((string) ($parsed['description'] ?? ''));
        $company = isset($parsed['company']) && is_string($parsed['company'])
            ? self::normalizeCompany($parsed['company'])
            : null;
        $city = isset($parsed['city']) && is_string($parsed['city']) && trim($parsed['city']) !== ''
            ? Str::limit(trim($parsed['city']), 120, '')
            : null;
        $allowedCategories = array_keys(AtsScoringService::jobKeywords());
        $rawCategory = isset($parsed['category']) && is_string($parsed['category'])
            ? strtolower(trim($parsed['category']))
            : null;
        $category = ($rawCategory !== null && in_array($rawCategory, $allowedCategories, true))
            ? $rawCategory
            : null;

        return [
            'is_job' => $isJob,
            'title' => Str::limit($title, 180, ''),
            'description' => Str::limit($description, 3000, ''),
            'company' => $company,
            'city' => $city,
            'category' => $category,
        ];
    }

    /**
     * Enriches a persisted JobNews record in place and marks `ai_enriched_at`.
     * Returns true if the record was updated.
     */
    public function enrichJob(JobNews $job): bool
    {
        if (! $this->isConfigured() || $job->ai_enriched_at !== null) {
            return false;
        }

        $result = $this->extract(
            rawText: (string) $job->body,
            currentTitle: $job->title,
            currentCompany: $job->company,
            currentLocation: $job->location,
        );

        if ($result === null) {
            return false;
        }

        if (! $result['is_job']) {
            $job->forceFill([
                'is_published' => false,
                'ai_enriched_at' => now(),
            ])->save();

            return true;
        }

        $updates = ['ai_enriched_at' => now()];

        // Only replace title when Gemini returned a verified non-date, clear job title.
        if ($this->classifier->isValidTitle($result['title'])) {
            $updates['title'] = $result['title'];
        }

        $cleanDescription = $this->applyLinks->sanitizeBodyForDisplay($result['description']);
        if (mb_strlen($cleanDescription) >= 20) {
            $updates['body'] = Str::limit($cleanDescription, 3000, '');
        }

        // Always accept Gemini's cleaned brand name (or clean the existing dirty
        // scraper string) so cross-channel duplicates share an identical company.
        if ($result['company'] !== null) {
            $updates['company'] = $result['company'];
        } elseif ($job->company !== null) {
            $cleanedExisting = self::normalizeCompany((string) $job->company);
            if ($cleanedExisting !== $job->company) {
                $updates['company'] = $cleanedExisting;
            }
        }

        // Treat Gemini's workplace city as authoritative over stale scraper location.
        if ($result['city'] !== null) {
            $updates['location'] = $result['city'];
        }

        // Re-run taxonomy matcher using Gemini's cleaned fields.
        $effectiveTitle = (string) ($updates['title'] ?? $job->title);
        $effectiveBody = (string) ($updates['body'] ?? $job->body);
        $effectiveLocation = (string) ($result['city'] ?? $updates['location'] ?? $job->location ?? '');
        $match = $this->matcher->match($effectiveTitle, $effectiveBody, $effectiveLocation);

        // Only let taxonomy override Gemini's non-general category when the CLEANED
        // TITLE itself matches a canonical JobTitle (not a stray body keyword).
        $titleOnlyMatch = $this->matcher->resolveJobTitle($effectiveTitle, '');

        if ($titleOnlyMatch !== null) {
            $updates['job_title_id'] = $titleOnlyMatch->id;
            $updates['category'] = $titleOnlyMatch->category;
        } elseif ($result['category'] !== null && $result['category'] !== 'general') {
            $updates['category'] = $result['category'];
            if ($match['job_title_id'] !== null && $match['category'] === $result['category']) {
                $updates['job_title_id'] = $match['job_title_id'];
            } else {
                $updates['job_title_id'] = null;
            }
        } elseif ($match['job_title_id'] !== null) {
            $updates['job_title_id'] = $match['job_title_id'];
            $updates['category'] = $match['category'];
        } elseif ($match['category'] !== null && $match['category'] !== 'general') {
            $updates['category'] = $match['category'];
        } elseif ($result['category'] !== null) {
            $updates['category'] = $result['category'];
        } elseif ($match['category'] !== null) {
            $updates['category'] = $match['category'];
        }

        if ($match['city'] !== null) {
            $updates['city'] = $match['city'];
        }
        if ($match['is_remote']) {
            $updates['is_remote'] = true;
        }

        // Recompute fingerprint from the cleaned title/company/city so cross-channel
        // deduplication matches the enriched job on subsequent scrapes.
        $effectiveCompany = $updates['company'] ?? $job->company;
        $effectiveCity = $updates['city'] ?? $job->city;
        $newFingerprint = JobNews::fingerprintFor(
            $effectiveTitle,
            $effectiveCompany,
            $effectiveCity,
            $job->apply_url ?? $job->apply_email,
        );
        $updates['fingerprint'] = $newFingerprint;

        // If another active job already shares this cleaned fingerprint without
        // a conflicting apply destination, unpublish this duplicate so users
        // aren't alerted twice for the same cross-posted vacancy.
        if ($newFingerprint !== null) {
            $original = JobNews::query()
                ->active()
                ->where('id', '!=', $job->id)
                ->where('fingerprint', $newFingerprint)
                ->orderBy('id')
                ->first();

            if ($original !== null) {
                $originalDest = $original->apply_url ?? $original->apply_email;
                $currentDest = $job->apply_url ?? $job->apply_email;
                $conflict = $originalDest !== null && $currentDest !== null
                    && JobNews::normalizeDestination($originalDest) !== JobNews::normalizeDestination($currentDest);

                if (! $conflict) {
                    $updates['is_published'] = false;
                }
            }
        }

        $job->forceFill($updates)->save();

        return true;
    }

    private function dailyCounterKey(): string
    {
        return 'gemini_jobs:daily:'.now()->toDateString();
    }

    /**
     * Strips scraper noise ("تعلن عن...", "توفر شاغر...", stray brackets/asterisks)
     * so company names stay clean brand names for display and fingerprinting.
     */
    public static function normalizeCompany(string $raw): ?string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }

        $clean = (string) preg_replace('/\s+(?:تعلن|يعلن|توفر|يوفر|تطلب|يطلب|تبحث|يبحث|عن وظيف|بمسمى|مع السيرة|في\s+(?:الرياض|جدة|الدمام|الخبر|مكة|المدينة|السعودية|المملكة)).*$/u', '', $clean);
        $clean = trim((string) preg_replace('/[\s*•:：\-–—|،,؛]+$/u', '', $clean));
        $clean = trim((string) preg_replace('/^[\s*•:：\-–—|،,؛]+/u', '', $clean));
        if (substr_count($clean, '(') > substr_count($clean, ')')) {
            $clean = trim((string) preg_replace('/\s*\([^)]*$/u', '', $clean));
        }
        $clean = trim((string) preg_replace('/\s{2,}/u', ' ', $clean));

        if ($clean === '' || mb_strlen($clean) < 2) {
            return null;
        }

        return Str::limit($clean, 160, '');
    }

    private function systemInstruction(): string
    {
        return implode("\n", [
            'You are a strict job-listing editor for Siratie (سيرتي), a Saudi career platform.',
            'Given a raw job post (Arabic or English), return ONLY valid JSON matching the schema:',
            '- is_job: true ONLY if this is an actual job vacancy/internship/Tamheer/GDP. Return false for courses, workshops, diplomas without employment, bare URLs, ads, news, or spam.',
            '- title: a clean, specific job title (e.g. "مهندس برمجيات أول", "مدير متجر", "Senior Accountant"). NEVER a date, weekday, Hijri/Gregorian number, emoji, hashtag, or vague placeholder like "وظيفة شاغرة" or "وظائف متنوعة". If multiple roles are listed, use the primary specific role or combine the top 2 roles concisely; if roles are unnamed for a known employer, include the employer (e.g. "وظائف في سدايا"). Keep the original language.',
            '- description: clean, structured Markdown in the post\'s original language (Arabic or English) summarizing the vacancy. Use concise "## " headings ONLY for sections supported by actual facts in the post (e.g. "## نبذة عن الوظيفة" / "## About the Role", "## المتطلبات" / "## Requirements", "## المزايا" / "## Benefits"), "- " bullet points for lists, and occasional **bold** emphasis for key labels. Strictly zero HTML tags, zero URLs, emails, Telegram @handles, hashtags, or heavy emojis. Never invent facts, salaries, benefits, or URLs not present in the post.',
            '- company: SHORT brand/employer name ONLY (e.g. "بنده للتجزئة", "سابك", "طيران الرياض", "مستشفى الملك خالد التخصصي للعيون"). Strip verbs like "تعلن/توفر/تطلب", job counts, cities, and brackets. Return null if no employer is explicitly named.',
            '- city: the WORKPLACE Saudi city name (e.g. "الرياض", "جدة", "الدمام", "الخبر") or "عن بعد" if remote — NOT the HQ or channel name. Return null if not stated.',
            '- category: classify using the exact enum value matching the job\'s primary field (e.g. "healthcare" for medical/nursing/doctors/clinical roles, "pharmacy" for pharmacists, "engineering" for civil/mechanical/electrical/safety/aircraft engineers, "software" for developers/IT, "data" for data/BI/AI analysts, "finance" for accounting/finance, "hr" for human resources, "sales" for sales/BD, "marketing" for marketing and digital/e-marketing ("التسويق الإلكتروني/الرقمي" is ALWAYS "marketing", NOT "ecommerce"), "legal" for legal/compliance, "supply_chain" for logistics/procurement, "hospitality" for hotel/tourism/events, "administration" for admin/customer service/government relations, "education" for teaching/training/translation, "creative" for design/media, "ecommerce" for e-commerce store operations/retail store management, "management" for executive/project management). Use "general" ONLY when the field is truly ambiguous.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'is_job' => ['type' => 'BOOLEAN'],
                'title' => ['type' => 'STRING'],
                'description' => ['type' => 'STRING'],
                'company' => ['type' => 'STRING', 'nullable' => true],
                'city' => ['type' => 'STRING', 'nullable' => true],
                'category' => [
                    'type' => 'STRING',
                    'enum' => array_keys(AtsScoringService::jobKeywords()),
                    'nullable' => true,
                ],
            ],
            'required' => ['is_job', 'title', 'description'],
        ];
    }

    private function logAiCall(string $model, int $durationMs, int $inputTokens, int $outputTokens): void
    {
        try {
            if (! Schema::hasTable('ai_call_logs')) {
                return;
            }
            AiCallLog::create([
                'operation' => 'job_enrich',
                'provider' => 'gemini',
                'model' => $model,
                'duration_ms' => $durationMs,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'was_response_cache_hit' => false,
            ]);
        } catch (Throwable) {
            // Never let telemetry logging break job enrichment.
        }
    }
}
