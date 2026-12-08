<?php

return [
    'api_key' => env('GEMINI_API_KEY'),

    // Default model for CV generation, analysis, and job matching (fast + strong Arabic/English).
    'model' => env('GEMINI_MODEL', 'gemini-4-hydrogen'),

    // Leave blank to auto-select AI Studio (AIza...) vs Vertex Express (AQ....).
    'base_url' => env('GEMINI_BASE_URL', ''),

    'timeout' => (int) env('GEMINI_TIMEOUT', 45),
    'generate_timeout' => (int) env('GEMINI_GENERATE_TIMEOUT', 75),
    'connect_timeout' => (int) env('GEMINI_CONNECT_TIMEOUT', 5),
];
