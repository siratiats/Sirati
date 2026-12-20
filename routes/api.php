<?php

use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\CvImproverController;
use App\Http\Controllers\Api\EducationWaitlistController;
use App\Http\Controllers\Api\I18nController;
use App\Http\Controllers\Api\SubscriptionPlanController;
use App\Http\Controllers\Api\SubscriptionWebhookController;
use App\Http\Controllers\Api\TelemetryController;
use App\Http\Controllers\Api\VaultController;
use App\Http\Controllers\CvAnalysisController;
use App\Http\Controllers\FcmTokenController;
use App\Http\Controllers\GeneratedCvController;
use App\Http\Controllers\JobMatchController;
use App\Http\Controllers\MobileAuthController;
use App\Http\Controllers\MobileContentController;
use App\Http\Controllers\NotificationEngagementController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\SocialAuthController;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Services\SocialAuth\SocialAuthProviders;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/revenuecat', [SubscriptionWebhookController::class, 'handleRevenueCat'])
    ->middleware('throttle:60,1,webhook-revenuecat');

Route::post('/auth/register', [MobileAuthController::class, 'register'])
    ->middleware('throttle:5,1,auth-register');
Route::post('/auth/login', [MobileAuthController::class, 'login'])
    ->middleware('throttle:5,1,auth-login');
Route::post('/auth/social/{provider}', [SocialAuthController::class, 'signIn'])
    ->whereIn('provider', SocialAuthProviders::names())
    ->middleware('throttle:10,1,auth-social');
Route::post('/auth/apple/callback', [SocialAuthController::class, 'appleCallback'])
    ->middleware('throttle:30,1,auth-apple-callback');
Route::post('/auth/forgot-password', [MobileAuthController::class, 'forgotPassword'])
    ->middleware('throttle:3,1,auth-forgot-password');
Route::post('/auth/reset-password', [MobileAuthController::class, 'resetPassword'])
    ->middleware('throttle:5,1,auth-reset-password');

// Remote app labels (public, read-only, published values only).
Route::middleware('throttle:60,1,api-i18n')->group(function () {
    Route::get('/i18n/languages', [I18nController::class, 'languages'])->name('api.i18n.languages');
    Route::get('/i18n/languages/{code}/strings', [I18nController::class, 'strings'])->name('api.i18n.strings');
});

Route::post('/site-visits', [TelemetryController::class, 'recordSiteVisit'])
    ->middleware('throttle:60,1,telemetry-site-visits');
Route::post('/mobile/app-installs', [TelemetryController::class, 'recordAppInstall'])
    ->middleware('throttle:30,1,telemetry-app-installs');

Route::get('/cities', [CityController::class, 'index'])
    ->middleware('throttle:60,1,api-cities')
    ->name('api.cities.index');

Route::middleware('throttle:60,1,mobile-public-content')->group(function () {
    Route::get('/mobile/subscription-plans', [SubscriptionPlanController::class, 'index']);
    Route::get('/mobile/education', [MobileContentController::class, 'education']);
    Route::get('/mobile/education/{educationContent}', [MobileContentController::class, 'educationShow']);
    Route::get('/mobile/cv-templates', [MobileContentController::class, 'cvTemplates']);
    Route::get('/mobile/job-titles', [MobileContentController::class, 'jobTitles']);
    Route::get('/mobile/cities', [MobileContentController::class, 'cities']);
    Route::get('/mobile/job-news', [MobileContentController::class, 'jobNews']);
    Route::get('/mobile/job-news/{jobNews}', [MobileContentController::class, 'jobNewsShow']);
});
Route::get('/generated-cvs/{generatedCv}/pdf', [GeneratedCvController::class, 'downloadPdf'])
    ->middleware('throttle:pdf')
    ->name('api.generated-cvs.pdf');

Route::middleware('auth:sanctum')->group(function () {
    // Available before email verification (verify flow + session basics).
    Route::get('/auth/me', [MobileAuthController::class, 'me']);
    Route::post('/subscriptions/restore', [SubscriptionWebhookController::class, 'restore'])
        ->middleware('throttle:6,1,subscriptions-restore');
    Route::post('/auth/logout', [MobileAuthController::class, 'logout']);
    Route::post('/auth/email/verify', [MobileAuthController::class, 'verifyEmail'])
        ->middleware('throttle:10,1,auth-email-verify');
    Route::post('/auth/email/resend', [MobileAuthController::class, 'resendVerification'])
        ->middleware('throttle:3,1,auth-email-resend');
    Route::delete('/auth/account', [MobileAuthController::class, 'deleteAccount'])
        ->middleware('throttle:5,1,auth-delete-account');

    // Everything else requires a verified email.
    Route::middleware(EnsureEmailIsVerified::class)->group(function () {
        Route::get('/mobile/education-interest/status', [EducationWaitlistController::class, 'status']);
        Route::post('/mobile/education-interest', [EducationWaitlistController::class, 'store'])
            ->middleware('throttle:10,1,education-interest');
        Route::post('/auth/change-password', [MobileAuthController::class, 'changePassword'])
            ->middleware('throttle:5,1,auth-change-password');
        Route::put('/auth/profile', [MobileAuthController::class, 'updateProfile']);
        Route::post('/auth/avatar', [MobileAuthController::class, 'uploadAvatar'])
            ->middleware('throttle:10,1,auth-avatar');
        Route::delete('/auth/avatar', [MobileAuthController::class, 'deleteAvatar']);
        Route::post('/fcm-tokens', [FcmTokenController::class, 'store']);
        Route::delete('/fcm-tokens', [FcmTokenController::class, 'destroy']);

        Route::get('/mobile/notification-preferences', [NotificationPreferenceController::class, 'show']);
        Route::put('/mobile/notification-preferences', [NotificationPreferenceController::class, 'update']);
        Route::post('/mobile/activity', [NotificationEngagementController::class, 'reportActivity'])
            ->middleware('throttle:30,1,mobile-activity');
        Route::post('/mobile/conversions', [NotificationEngagementController::class, 'reportConversion'])
            ->middleware('throttle:30,1,mobile-conversions');

        Route::get('/mobile/dashboard', [MobileContentController::class, 'dashboard']);
        Route::get('/mobile/my-cvs', [MobileContentController::class, 'myCvs']);
        Route::get('/mobile/notifications', [MobileContentController::class, 'notifications']);
        Route::post('/mobile/notifications/read-all', [MobileContentController::class, 'markAllNotificationsRead']);
        Route::post('/mobile/notifications/{notification}/read', [MobileContentController::class, 'markNotificationRead']);
        Route::post('/mobile/notifications/{notification}/opened', [NotificationEngagementController::class, 'markOpened']);

        Route::get('/cv-analyses', [CvAnalysisController::class, 'indexApi']);
        Route::post('/cv-analyses', [CvAnalysisController::class, 'storeApi'])
            ->middleware('throttle:ai-heavy');
        Route::get('/cv-analyses/{analysis}', [CvAnalysisController::class, 'showApi']);
        Route::get('/cv-analyses/{analysis}/enhancement-gaps', [CvAnalysisController::class, 'enhancementGapsApi']);
        Route::post('/cv-analyses/{analysis}/generated-cv', [GeneratedCvController::class, 'storeFromAnalysisApi'])
            ->middleware('throttle:ai-heavy');
        Route::get('/analyses/{analysis}/enhancement-gaps', [CvAnalysisController::class, 'enhancementGapsApi']);
        Route::post('/analyses/{analysis}/generate-cv', [GeneratedCvController::class, 'storeFromAnalysisApi'])
            ->middleware('throttle:ai-heavy');

        // "حسّن سيرتك" (Improve Your CV): upload/analyze -> reviewable suggestions -> GeneratedCv
        Route::post('/cv-improver/sessions', [CvImproverController::class, 'createSession'])
            ->middleware('throttle:ai-heavy');
        Route::get('/cv-improver/sessions/{analysis}', [CvImproverController::class, 'showSession'])
            ->whereNumber('analysis')
            ->middleware('throttle:60,1,cv-improver-read');
        Route::post('/cv-improver/sessions/{analysis}/apply', [CvImproverController::class, 'applySession'])
            ->whereNumber('analysis')
            ->middleware('throttle:ai-heavy');

        Route::middleware('throttle:ai-heavy')->group(function () {
            Route::post('/job-matches', [JobMatchController::class, 'store']);
            Route::post('/job-matches/{id}/retry-advice', [JobMatchController::class, 'retryAdvice'])
                ->whereNumber('id');
        });
        Route::middleware('throttle:60,1,job-matches-read')->group(function () {
            Route::get('/job-matches/{id}', [JobMatchController::class, 'show'])
                ->whereNumber('id');
            Route::post('/job-matches/{id}/apply-suggestions', [JobMatchController::class, 'applySuggestions'])
                ->whereNumber('id');
        });

        Route::get('/generated-cvs', [GeneratedCvController::class, 'indexApi']);
        Route::post('/generated-cvs', [GeneratedCvController::class, 'storeApi'])
            ->middleware('throttle:ai-heavy');
        Route::post('/generated-cvs/enhance-job-description', [GeneratedCvController::class, 'enhanceJobDescription'])
            ->middleware('throttle:ai-light');
        Route::post('/generated-cvs/enhance-field', [GeneratedCvController::class, 'enhanceField'])
            ->middleware('throttle:ai-light');
        Route::get('/generated-cvs/{generatedCv}/download', [GeneratedCvController::class, 'downloadPdfApi'])
            ->middleware('throttle:pdf');
        Route::get('/generated-cvs/{generatedCv}/preview', [GeneratedCvController::class, 'previewHtmlApi'])
            ->middleware('throttle:pdf');
        Route::get('/generated-cvs/{generatedCv}/template-switch', [GeneratedCvController::class, 'previewTemplateSwitch']);
        Route::get('/generated-cvs/{generatedCv}', [GeneratedCvController::class, 'showApi']);
        Route::match(['put', 'patch'], '/generated-cvs/{generatedCv}', [GeneratedCvController::class, 'updateApi'])
            ->middleware('throttle:ai-heavy');
        Route::post('/generated-cvs/{generatedCv}/cancel', [GeneratedCvController::class, 'cancelApi']);
        Route::post('/generated-cvs/{generatedCv}/retry', [GeneratedCvController::class, 'retryApi'])
            ->middleware('throttle:ai-heavy');
        Route::delete('/generated-cvs/{generatedCv}', [GeneratedCvController::class, 'destroyApi']);
        Route::post('/generated-cvs/{generatedCv}/duplicate', [GeneratedCvController::class, 'duplicateApi']);

        // Document Vault ("ملفاتي / مخزن الملفات" — Pro-only storage + 1-year retention)
        Route::get('/vault/overview', [VaultController::class, 'overview']);
        Route::post('/vault/folders', [VaultController::class, 'storeFolder']);
        Route::patch('/vault/folders/{folder}', [VaultController::class, 'updateFolder']);
        Route::delete('/vault/folders/{folder}', [VaultController::class, 'destroyFolder']);
        Route::get('/vault/folders/{folder}/files', [VaultController::class, 'listFiles']);
        Route::post('/vault/folders/{folder}/files', [VaultController::class, 'storeFile'])
            ->middleware('throttle:30,1,vault-upload');
        Route::patch('/vault/files/{file}', [VaultController::class, 'updateFile']);
        Route::get('/vault/files/{file}/download', [VaultController::class, 'downloadFile'])
            ->middleware('throttle:60,1,vault-download');
        Route::delete('/vault/files/{file}', [VaultController::class, 'destroyFile']);
    });
});
