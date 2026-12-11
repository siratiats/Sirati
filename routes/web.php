<?php

use App\Http\Controllers\Admin\CvTemplateController as AdminCvTemplateController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\EducationController as AdminEducationController;
use App\Http\Controllers\Admin\EducationWaitlistController as AdminEducationWaitlistController;
use App\Http\Controllers\Admin\HealthController as AdminHealthController;
use App\Http\Controllers\Admin\JobNewsController as AdminJobNewsController;
use App\Http\Controllers\Admin\LabelController;
use App\Http\Controllers\Admin\LanguageController;
use App\Http\Controllers\Admin\NotificationController as AdminNotificationController;
use App\Http\Controllers\Admin\RecordController as AdminRecordController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\AdminAuthController;
use App\Http\Controllers\CvAnalysisController;
use App\Http\Controllers\GeneratedCvController;
use App\Http\Controllers\LandingLeadController;
use App\Http\Controllers\PublicJobsController;
use App\Support\LandingContent;
use Illuminate\Support\Facades\Route;

Route::get('/.well-known/apple-app-site-association', [PublicJobsController::class, 'appleAppSiteAssociation'])
    ->name('well-known.aasa');
Route::get('/.well-known/assetlinks.json', [PublicJobsController::class, 'assetLinks'])
    ->name('well-known.assetlinks');

Route::middleware('throttle:60,1,web-public')->group(function () {
    Route::get('/', function () {
        $staticHome = public_path('index.html');
        if (file_exists($staticHome)) {
            return response()->file($staticHome, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        return view('welcome', ['cms' => new LandingContent()]);
    })->name('landing');

    // The public site is one landing page plus /privacy/, /terms/, and /delete-account/ (static files in public/).
    // Old inner pages now live as sections of the landing page; keep their URLs working.
    Route::permanentRedirect('/privacy-policy', '/privacy/')->name('privacy-policy');
    Route::get('/delete-account', function () {
        $staticPage = public_path('delete-account/index.html');
        if (file_exists($staticPage)) {
            return response()->file($staticPage, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        abort(404);
    })->name('delete-account');
    Route::get('/en/delete-account', function () {
        $staticPage = public_path('en/delete-account/index.html');
        if (file_exists($staticPage)) {
            return response()->file($staticPage, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        abort(404);
    })->name('en.delete-account');
    foreach (['' => '/', 'en/' => '/en/'] as $prefix => $home) {
        foreach ([
            'about' => 'about',
            'contact' => 'footer',
            'ats-cv-checker' => 'services',
            'cv-templates' => 'services',
            'cv-builder' => 'services',
        ] as $oldPage => $section) {
            Route::permanentRedirect('/'.$prefix.$oldPage, $home.'#'.$section);
        }
    }

    Route::get('/sitemap-jobs.xml', [PublicJobsController::class, 'sitemap'])->name('public.jobs.sitemap');
    Route::get('/jobs', [PublicJobsController::class, 'index'])->name('public.jobs.index');
    Route::get('/en/jobs', [PublicJobsController::class, 'index'])->name('public.jobs.index.en');
    Route::get('/jobs/city/{city}', [PublicJobsController::class, 'city'])
        ->where('city', '[a-z_]+')
        ->name('public.jobs.city');
    Route::get('/jobs/category/{category}', [PublicJobsController::class, 'category'])
        ->where('category', '[a-z_]+')
        ->name('public.jobs.category');
    Route::get('/go/jobs/{jobId}/{action}', [PublicJobsController::class, 'trackClick'])
        ->whereNumber('jobId')
        ->whereIn('action', ['apply', 'app', 'tailor'])
        ->name('public.jobs.go');
    Route::get('/jobs/{jobId}-{slug}', [PublicJobsController::class, 'show'])
        ->whereNumber('jobId')
        ->where('slug', '[A-Za-z0-9\-]+')
        ->name('public.jobs.show.slug');
    Route::get('/jobs/{jobId}', [PublicJobsController::class, 'show'])
        ->whereNumber('jobId')
        ->name('public.jobs.show');

    Route::post('/landing-leads', [LandingLeadController::class, 'store'])
        ->middleware('throttle:landing-leads')
        ->name('landing-leads.store');

    Route::redirect('/login', '/admin/login')->name('login');

    Route::get('/analyze', [CvAnalysisController::class, 'create'])->name('analyses.create');
    Route::post('/analyze', [CvAnalysisController::class, 'store'])
        ->middleware('throttle:ai-heavy')
        ->name('analyses.store');
    Route::get('/analyses/{analysis}', [CvAnalysisController::class, 'show'])->name('analyses.show');

    Route::get('/generate-cv', [GeneratedCvController::class, 'create'])->name('generated-cvs.create');
    Route::post('/generate-cv', [GeneratedCvController::class, 'store'])
        ->middleware('throttle:ai-heavy')
        ->name('generated-cvs.store');
    Route::get('/generated-cvs/{generatedCv}', [GeneratedCvController::class, 'show'])->name('generated-cvs.show');
    Route::get('/generated-cvs/{generatedCv}/pdf', [GeneratedCvController::class, 'downloadPdf'])->name('generated-cvs.pdf');
});

Route::middleware(['guest', 'admin.headers'])->group(function () {
    Route::get('/admin/login', [AdminAuthController::class, 'create'])->name('admin.login');
    Route::post('/admin/login', [AdminAuthController::class, 'store'])
        ->middleware('throttle:admin-login')
        ->name('admin.login.store');
});

Route::middleware(['auth', 'admin.headers'])->group(function () {
    Route::post('/admin/logout', [AdminAuthController::class, 'destroy'])->name('admin.logout');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'admin', 'admin.headers'])->group(function () {
    Route::get('/', [AdminDashboardController::class, 'index'])->name('index');
    Route::get('/metrics.json', [AdminDashboardController::class, 'metricsJson'])
        ->middleware('throttle:30,1,admin-metrics')
        ->name('metrics.json');
    Route::post('/jobs/enrich-gemini', [AdminJobNewsController::class, 'enrichWithGemini'])
        ->middleware('throttle:6,1,admin-enrich-gemini')
        ->name('jobs.enrich-gemini');
    Route::get('/templates', [AdminCvTemplateController::class, 'index'])->name('cv-templates.index');
    Route::get('/education', [AdminEducationController::class, 'index'])->name('education.index');
    Route::get('/jobs', [AdminJobNewsController::class, 'index'])->name('jobs.index');
    Route::get('/leads', [AdminRecordController::class, 'leads'])->name('leads.index');
    Route::get('/education-waitlist', [AdminEducationWaitlistController::class, 'index'])->name('education-waitlist.index');
    Route::get('/education-waitlist/export', [AdminEducationWaitlistController::class, 'export'])->name('education-waitlist.export');
    Route::get('/analyses', [AdminRecordController::class, 'analyses'])->name('analyses.index');
    Route::get('/generated-cvs', [AdminRecordController::class, 'generatedCvs'])->name('generated-cvs.index');
    Route::get('/notifications', [AdminNotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/count', [AdminNotificationController::class, 'recipientCount'])->name('notifications.count');
    Route::post('/notifications/send', [AdminNotificationController::class, 'send'])->name('notifications.send');
    Route::post('/cv-templates', [AdminCvTemplateController::class, 'store'])->name('cv-templates.store');
    Route::patch('/cv-templates/{cvTemplate}', [AdminCvTemplateController::class, 'update'])->name('cv-templates.update');
    Route::post('/cv-templates/{cvTemplate}/default', [AdminCvTemplateController::class, 'setDefault'])->name('cv-templates.default');
    Route::delete('/cv-templates/{cvTemplate}', [AdminCvTemplateController::class, 'destroy'])->name('cv-templates.destroy');
    Route::post('/education-contents', [AdminEducationController::class, 'store'])->name('education-contents.store');
    Route::delete('/education-contents/{educationContent}', [AdminEducationController::class, 'destroy'])->name('education-contents.destroy');
    Route::post('/job-news', [AdminJobNewsController::class, 'store'])->name('job-news.store');
    Route::post('/job-news/bulk', [AdminJobNewsController::class, 'bulk'])->name('job-news.bulk');
    Route::post('/job-news/import', [AdminJobNewsController::class, 'import'])->name('job-news.import');
    Route::post('/job-news/sync-from-sheet', [AdminJobNewsController::class, 'syncFromSheet'])->name('job-news.sync');
    Route::get('/job-news/template.csv', [AdminJobNewsController::class, 'downloadTemplate'])->name('job-news.template');
    Route::patch('/job-news/{jobNews}', [AdminJobNewsController::class, 'update'])->name('job-news.update');
    Route::delete('/job-news/{jobNews}', [AdminJobNewsController::class, 'destroy'])->name('job-news.destroy');
    Route::post('/users/{user}/grant-premium', [AdminUserController::class, 'grantPremium'])->name('users.grant-premium');
    Route::post('/users/{user}/revoke-premium', [AdminUserController::class, 'revokePremium'])->name('users.revoke-premium');

    // Localization admin
    Route::get('/languages', [LanguageController::class, 'index'])->name('languages.index');
    Route::post('/languages', [LanguageController::class, 'store'])->name('languages.store');
    Route::patch('/languages/{code}', [LanguageController::class, 'update'])->name('languages.update');
    Route::post('/languages/{code}/publish', [LanguageController::class, 'publish'])->name('languages.publish');
    Route::post('/languages/{code}/rollback', [LanguageController::class, 'rollback'])->name('languages.rollback');
    Route::delete('/languages/{code}', [LanguageController::class, 'destroy'])->name('languages.destroy');
    Route::get('/labels', [LabelController::class, 'index'])->name('labels.index');
    Route::get('/labels/screens/{screen}/{locale}', [LabelController::class, 'screenImage'])
        ->where(['screen' => '[A-Za-z0-9][A-Za-z0-9_-]*', 'locale' => '[A-Za-z0-9_-]+'])
        ->name('labels.screens.image');
    Route::put('/labels/{code}', [LabelController::class, 'update'])->name('labels.update');
    Route::post('/labels/{code}/bulk', [LabelController::class, 'bulk'])->name('labels.bulk');
    Route::post('/labels/{code}/discard', [LabelController::class, 'discard'])->name('labels.discard');
    Route::post('/labels/{code}/import', [LabelController::class, 'import'])->name('labels.import');
    Route::get('/labels/{code}/export', [LabelController::class, 'export'])->name('labels.export');

    // Admin monitoring
    Route::get('/health', [AdminHealthController::class, 'index'])->name('health.index');
    Route::post('/health/failed-jobs/retry-all', [AdminHealthController::class, 'retryAll'])->name('health.failed.retry-all');
    Route::post('/health/failed-jobs/{id}/retry', [AdminHealthController::class, 'retry'])
        ->where('id', '[A-Za-z0-9-]+')
        ->name('health.failed.retry');
    Route::post('/health/failed-jobs/{id}/forget', [AdminHealthController::class, 'forget'])
        ->where('id', '[A-Za-z0-9-]+')
        ->name('health.failed.forget');
    Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
    Route::get('/users/{user}', [AdminUserController::class, 'show'])->name('users.show');
});
