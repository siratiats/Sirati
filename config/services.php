<?php

use App\Support\Env;

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    // Sign in with Google: every OAuth client ID (web, Android, iOS) whose
    // ID tokens the API accepts. Empty = the endpoint fails closed (503).
    'google' => [
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_CLIENT_IDS', ''))))),
    ],

    // Sign in with Apple: the iOS bundle id and the Services ID (Android
    // web flow) accepted as the ID token audience, plus the Sign in with
    // Apple key used to exchange and revoke tokens. Any missing = 503.
    'apple' => [
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('APPLE_CLIENT_IDS', ''))))),
        'team_id' => env('APPLE_TEAM_ID'),
        'key_id' => env('APPLE_KEY_ID'),
        'private_key' => env('APPLE_PRIVATE_KEY'),
        'private_key_path' => env('APPLE_PRIVATE_KEY_PATH'),
        'service_id' => env('APPLE_SERVICE_ID', 'com.sirati.signin'),
        'redirect_uri' => env('APPLE_REDIRECT_URI', 'https://siratie.com/api/auth/apple/callback'),
        'android_package' => env('APPLE_ANDROID_PACKAGE', 'com.sirati.sirati'),
        'app_store_id' => env('IOS_APP_STORE_ID', '6800760606'),
        'app_store_url' => env('IOS_APP_STORE_URL', 'https://apps.apple.com/app/siratie/id6800760606'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4.1-mini'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'timeout' => (int) env('OPENAI_TIMEOUT', 30),
        'connect_timeout' => (int) env('OPENAI_CONNECT_TIMEOUT', 5),
    ],

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        // Haiku 5.5 ($1/$5 per MTok) is the closest tier to gpt-4.1-mini for the
        // bake-off. Sonnet 5.5 is at $3/$15 and would measure a model you would
        // not ship on cost grounds anyway.
        'model' => env('ANTHROPIC_MODEL', 'claude-haiku-5-5'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
        'version' => env('ANTHROPIC_VERSION', '2023-06-01'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 30),
        // Long outputs (generate_cv, analysis_advice, job_match); see AiTimeouts::ANTHROPIC_LONG_TIMEOUT.
        'generate_timeout' => (int) env('ANTHROPIC_GENERATE_TIMEOUT', 75),
        'connect_timeout' => (int) env('ANTHROPIC_CONNECT_TIMEOUT', 5),
    ],

    'deepinfra' => [
        'api_key' => env('DEEPINFRA_API_KEY'),
        'model' => env('DEEPINFRA_MODEL', 'Qwen/Qwen2.5-72B-Instruct'),
        'model_ar' => env('DEEPINFRA_MODEL_AR', 'Qwen/Qwen2.5-72B-Instruct'),
        'model_en' => env('DEEPINFRA_MODEL_EN', 'meta-llama/Llama-3.3-70B-Instruct-Turbo'),
        'fast_model' => env('DEEPINFRA_FAST_MODEL', 'Qwen/Qwen2.5-72B-Instruct'),
        'fast_model_ar' => env('DEEPINFRA_FAST_MODEL_AR', env('DEEPINFRA_MODEL_AR', 'Qwen/Qwen2.5-72B-Instruct')),
        'fast_model_en' => env('DEEPINFRA_FAST_MODEL_EN', env('DEEPINFRA_MODEL_EN', 'meta-llama/Llama-3.3-70B-Instruct-Turbo')),
        'base_url' => env('DEEPINFRA_BASE_URL', 'https://api.deepinfra.com/v1/openai'),
        'timeout' => (int) env('DEEPINFRA_TIMEOUT', 45),
        // generate_cv / analysis_advice. Must stay <= AiTimeouts::FALLBACK_BUDGET_SECONDS.
        'generate_timeout' => (int) env('DEEPINFRA_GENERATE_TIMEOUT', 90),
        'connect_timeout' => (int) env('DEEPINFRA_CONNECT_TIMEOUT', 5),
    ],

    'cv_ai' => [
        // Default is claude (Haiku 5.5, see .env.example); deepinfra / openai remain
        // selectable and openai is the fallback. The env() default stays openai so an
        // unset CV_AI_PROVIDER (phpunit) never calls a paid provider.
        'provider' => env('CV_AI_PROVIDER', 'openai'),
        'queue' => env('CV_AI_QUEUE', 'ai'),
        // In-job Gemini fallback when CV_AI_PROVIDER=claude. Disable when
        // GEMINI_API_KEY is set solely for job enrichment/PDF extraction so
        // the GenerateCv* worst-case budget stays inside JOB_SECONDS (180s).
        'claude_gemini_fallback' => \App\Support\Env::nullableBool('CV_AI_CLAUDE_GEMINI_FALLBACK') ?? true,
        'response_cache_enabled' => filter_var(
            env('CV_AI_RESPONSE_CACHE_ENABLED', true),
            FILTER_VALIDATE_BOOL,
        ),
        'response_cache_ttl' => [
            // analysisAdvice / generateCv: 7 days; enhanceJobDescription: 24 hours
            'analysis_advice' => (int) env('CV_AI_CACHE_TTL_ANALYSIS', 60 * 60 * 24 * 7),
            'generate_cv' => (int) env('CV_AI_CACHE_TTL_GENERATE', 60 * 60 * 24 * 7),
            'enhance_job_description' => (int) env('CV_AI_CACHE_TTL_ENHANCE', 60 * 60 * 24),
            'enhance_cv_field' => (int) env('CV_AI_CACHE_TTL_ENHANCE_FIELD', 60 * 60 * 24),
        ],
    ],

    'admin' => [
        'access_token' => env('ADMIN_ACCESS_TOKEN'),
        'emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_EMAILS', ''))))),
    ],

    'jobs_sheet' => [
        'csv_url' => env('JOBS_SHEET_CSV_URL'),
    ],

    'careerjet' => [
        'affid' => env('CAREERJET_AFFID'),
    ],

    'jooble' => [
        'api_key' => env('JOOBLE_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'revenuecat' => [
        'webhook_secret' => Env::string('REVENUECAT_WEBHOOK_SECRET'),
        // Secret (sk_) REST key: restore and transfers re-read subscribers.
        'api_key' => Env::string('REVENUECAT_API_KEY'),
        // The RevenueCat entitlement that grants Siratie Premium. Required:
        // no implicit default; missing fails closed outside local/testing.
        'entitlement_id' => Env::string('REVENUECAT_ENTITLEMENT_ID'),
    ],

    'typst' => [
        'enabled' => Env::nullableBool('TYPST_ENABLED') ?? true,
        'binary' => Env::stringOrDefault('TYPST_BINARY', 'typst'),
        'timeout' => Env::positiveInt('TYPST_TIMEOUT', 5),
        'font_paths' => array_values(array_filter([
            resource_path('fonts/ibm-plex-sans-arabic'),
            resource_path('fonts/liberation-sans'),
            ...array_map('trim', explode(PATH_SEPARATOR, (string) env('TYPST_FONT_PATHS', ''))),
        ])),
    ],

    'mobile_links' => [
        'android_package' => env('ANDROID_APP_PACKAGE', 'com.sirati.sirati'),
        'android_play_url' => env('ANDROID_PLAY_URL', 'https://play.google.com/store/apps/details?id=com.sirati.sirati'),
        'android_sha256_fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env('ANDROID_APP_SHA256_CERT_FINGERPRINTS', ''))))),
        'ios_bundle_id' => env('IOS_BUNDLE_ID', 'com.sirati.sirati'),
        'ios_team_id' => env('APPLE_TEAM_ID', ''),
        'ios_app_store_id' => env('IOS_APP_STORE_ID', '6800760606'),
        'ios_app_store_url' => env('IOS_APP_STORE_URL', 'https://apps.apple.com/app/siratie/id6800760606'),
    ],

    'pdf' => [
        'pdftotext_binary' => Env::stringOrDefault('PDFTOTEXT_BINARY', 'pdftotext'),
        'pdftotext_timeout' => Env::positiveInt('PDFTOTEXT_TIMEOUT', 10),
        'gemini_fallback_enabled' => Env::nullableBool('PDF_GEMINI_FALLBACK_ENABLED') ?? true,
        'gemini_timeout' => Env::positiveInt('PDF_GEMINI_TIMEOUT', 30),
        'gemini_max_bytes' => Env::positiveInt('PDF_GEMINI_MAX_BYTES', 6 * 1024 * 1024),
        'gemini_daily_limit' => Env::positiveInt('PDF_GEMINI_DAILY_LIMIT', 150),
    ],

];
