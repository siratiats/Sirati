<?php

use App\Support\Env;

$trialDays = Env::nullableInt('SUBSCRIPTION_TRIAL_DAYS') ?? 0;

return [

    /*
    |--------------------------------------------------------------------------
    | Master switch
    |--------------------------------------------------------------------------
    |
    | While this is explicitly false the app behaves exactly as it did before: every user
    | downloads, enhances and reads the full analysis. Turn it on only after the
    | App Store subscriptions are live and RevenueCat is delivering webhooks,
    | otherwise paying users would be locked out of features they bought.
    |
    */

    // Only an explicit boolean token decides. Unset, empty or null tokens
    // resolve to null and fail closed outside local/testing. Malformed values
    // throw MalformedEnv at config load / config:cache time.
    'enabled' => Env::nullableBool('MONETIZATION_ENABLED'),

    // Job Match is always premium-only, independently of the master switch.
    // Must be a strictly positive integer; malformed or non-positive throws MalformedEnv.
    'job_match' => [
        'daily_limit' => Env::positiveInt('JOB_MATCH_DAILY_LIMIT', 20),
    ],

    // Document Vault ("ملفاتي / مخزن الملفات"): Pro-only storage with 1-year
    // post-expiry retention (after a 3-day billing retry grace window) followed
    // by automatic deletion. Disk-agnostic (`VAULT_DISK=vault_local` -> `s3`/R2).
    'vault' => [
        'disk' => Env::stringOrDefault('VAULT_DISK', 'vault_local'),
        'max_storage_bytes' => Env::positiveInt('VAULT_MAX_STORAGE_BYTES', 500 * 1024 * 1024), // 500 MB default / top tier
        'max_file_bytes' => Env::positiveInt('VAULT_MAX_FILE_BYTES', 10 * 1024 * 1024), // 10 MB
        'max_files' => Env::positiveInt('VAULT_MAX_FILES', 120),
        'max_folders' => Env::positiveInt('VAULT_MAX_FOLDERS', 20),
        'retention_days' => Env::positiveInt('VAULT_RETENTION_DAYS', 365),
        'billing_grace_days' => Env::nullableInt('VAULT_BILLING_GRACE_DAYS') ?? 3,
        'min_free_disk_bytes' => Env::nullableInt('VAULT_MIN_FREE_DISK_BYTES') ?? (5 * 1024 * 1024 * 1024), // 5 GB floor
    ],

    /*
    |--------------------------------------------------------------------------
    | What the free tier keeps
    |--------------------------------------------------------------------------
    |
    | The free experience is deliberately generous on *discovery* (preview, ATS
    | score, job board) and closed on *delivery* (clean PDF, AI rewriting). The
    | user must feel the value before the paywall, not after it.
    |
    */

    'free' => [
        // Watermarked HTML preview of the CV.
        'preview' => true,

        // Clean PDF download.
        'download' => false,

        // AI field / job-description rewriting.
        'enhancements' => false,

        // Jobs tab stays free forever - it is the weekly return hook.
        'jobs' => true,

        // New CV generations allowed per calendar day. Null at runtime disables
        // the quota in local/testing and closes it (0) in deployed environments.
        'daily_cv_generations' => Env::nullableInt('FREE_DAILY_CV_GENERATIONS') ?? 1,

        // Regenerations on an existing CV's content allowed per calendar day.
        'daily_cv_edit_regenerations' => Env::nullableInt('FREE_DAILY_CV_EDIT_REGENERATIONS') ?? 2,

        // New analyses allowed per calendar day.
        'daily_analyses' => Env::nullableInt('FREE_DAILY_ANALYSES') ?? 2,

        // Number of unlocked reviewable suggestions shown in "Improve Your CV" for free users.
        'cv_improver_free_suggestions' => Env::nullableInt('FREE_CV_IMPROVER_SUGGESTIONS') ?? 3,

        // How much of a finished analysis a free user can read. The score is
        // always visible; the fixes are what they pay for.
        'analysis' => [
            'strengths' => 2,
            'weaknesses' => 2,
            'keywords_found' => 5,
            'keywords_missing' => 0,
            'quick_wins' => 1,
            'ai_feedback' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Plans shown on the paywall
    |--------------------------------------------------------------------------
    |
    | product_id must match the App Store Connect product identifier exactly.
    | The prices here are for display only - Apple is the merchant of record and
    | the storefront price it returns always wins.
    |
    */

    'currency' => Env::stringOrDefault('SUBSCRIPTION_CURRENCY', 'SAR'),

    'trial_days' => $trialDays,

    'plans' => [
        [
            'key' => 'monthly',
            'product_id' => Env::stringOrDefault('APPLE_PRODUCT_MONTHLY', 'com.sirati.pro.monthly'),
            'period' => 'P1M',
            'period_months' => 1,
            'price' => 19.99,
            'trial_days' => $trialDays,
            'vault_max_files' => Env::positiveInt('VAULT_MAX_FILES_MONTHLY', 50),
            'vault_max_storage_bytes' => Env::positiveInt('VAULT_MAX_STORAGE_BYTES_MONTHLY', 150 * 1024 * 1024),
            // Catalog labels (#12), editable in the admin Labels page.
            'name_key' => 'serverPlanMonthlyName',
            'badge_key' => null,
            'is_default' => false,
        ],
        [
            'key' => 'semiannual',
            'product_id' => Env::stringOrDefault('APPLE_PRODUCT_SEMIANNUAL', 'com.sirati.pro.semiannual'),
            'period' => 'P6M',
            'period_months' => 6,
            'price' => 99.00,
            'trial_days' => $trialDays,
            'vault_max_files' => Env::positiveInt('VAULT_MAX_FILES_SEMIANNUAL', 80),
            'vault_max_storage_bytes' => Env::positiveInt('VAULT_MAX_STORAGE_BYTES_SEMIANNUAL', 300 * 1024 * 1024),
            'name_key' => 'serverPlanSixMonthsName',
            'badge_key' => 'serverPlanSixMonthsBadge',
            'is_default' => true,
        ],
        [
            'key' => 'annual',
            'product_id' => Env::stringOrDefault('APPLE_PRODUCT_ANNUAL', 'com.sirati.pro.annual'),
            'period' => 'P1Y',
            'period_months' => 12,
            'price' => 179.99,
            'trial_days' => $trialDays,
            'vault_max_files' => Env::positiveInt('VAULT_MAX_FILES_ANNUAL', 120),
            'vault_max_storage_bytes' => Env::positiveInt('VAULT_MAX_STORAGE_BYTES_ANNUAL', 500 * 1024 * 1024),
            'name_key' => 'serverPlanAnnualName',
            'badge_key' => null,
            'is_default' => false,
        ],
    ],
];
