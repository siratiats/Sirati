<?php

return [
    // Enable/disable hybrid Gemini job title & description enrichment.
    'enabled' => filter_var(env('GEMINI_JOBS_ENABLED', true), FILTER_VALIDATE_BOOL),

    // Dedicated Gemini API key for jobs (falls back to GEMINI_API_KEY).
    'api_key' => env('GEMINI_JOBS_API_KEY', env('GEMINI_API_KEY')),

    // Fast, low-cost model ideal for structured Arabic/English job extraction.
    'model' => env('GEMINI_JOBS_MODEL', 'gemini-3.5-flash-lite'),

    // Leave blank to auto-select AI Studio (AIza...) vs Vertex Express (AQ....).
    'base_url' => env('GEMINI_BASE_URL', ''),

    'timeout' => (int) env('GEMINI_JOBS_TIMEOUT', 20),
    'connect_timeout' => (int) env('GEMINI_JOBS_CONNECT_TIMEOUT', 5),

    // Queue connection/name for async enrichment jobs.
    'queue' => env('GEMINI_JOBS_QUEUE', 'default'),

    // Hard daily cap on Gemini job enrichment calls to bound API spend.
    'daily_limit' => (int) env('GEMINI_JOBS_DAILY_LIMIT', 250),
];
