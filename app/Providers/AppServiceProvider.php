<?php

namespace App\Providers;

use App\Contracts\CvAiProvider;
use App\Models\AppLanguage;
use App\Models\GeneratedCv;
use App\Models\User;
use App\Observers\AppLanguageObserver;
use App\Observers\GeneratedCvObserver;
use App\Services\Ai\CachedCvAiProvider;
use App\Services\ClaudeCvService;
use App\Services\DeepInfraCvService;
use App\Services\ErrorReporter;
use App\Services\GeminiCvService;
use App\Services\HealthMonitor;
use App\Services\I18n\CatalogTranslationLoader;
use App\Services\I18n\ServerText;
use App\Services\OpenAiCvService;
use App\View\Composers\AdminNavigationComposer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(OpenAiCvService::class);
        $this->app->singleton(ClaudeCvService::class);
        $this->app->singleton(GeminiCvService::class);

        // Per request / queued job, so a published label edit is read at once (#12).
        $this->app->scoped(ServerText::class);
        $this->app->extend('translation.loader', fn ($loader) => new CatalogTranslationLoader($loader));

        $this->app->singleton(CvAiProvider::class, function ($app): CvAiProvider {
            $driver = strtolower((string) config('services.cv_ai.provider', 'openai'));

            $concrete = match ($driver) {
                'openai' => $app->make(OpenAiCvService::class),
                'gemini', 'google' => $app->make(GeminiCvService::class),
                'claude', 'anthropic' => $app->make(ClaudeCvService::class),
                'deepinfra', 'qwen', 'kimi' => $app->make(DeepInfraCvService::class),
                default => throw new InvalidArgumentException(
                    "Unsupported CV_AI_PROVIDER [{$driver}]. Use openai, gemini, claude, or deepinfra."
                ),
            };

            if (! config('services.cv_ai.response_cache_enabled', true)) {
                return $concrete;
            }

            // Pass the ACTIVE provider/model so cache keys are namespaced per
            // vendor. Omitting these would let a Claude/Gemini run read OpenAI's
            // cached responses and invalidate any quality comparison.
            $provider = match ($driver) {
                'claude', 'anthropic' => 'anthropic',
                'gemini', 'google' => 'gemini',
                'deepinfra', 'qwen', 'kimi' => 'deepinfra',
                default => 'openai',
            };
            $model = $provider === 'gemini'
                ? (string) config('gemini.model', 'gemini-2.5-flash')
                : CachedCvAiProvider::modelForProvider($provider);

            return new CachedCvAiProvider(
                $concrete,
                $provider,
                $model,
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        GeneratedCv::observe(GeneratedCvObserver::class);
        AppLanguage::observe(AppLanguageObserver::class);
        $pdfObserver = app(GeneratedCvObserver::class);
        User::updated($pdfObserver->userUpdated(...));

        Event::listen(DiagnosingHealth::class, function (): void {
            app(HealthMonitor::class)->assertHealthy();
        });

        Queue::looping(function (Looping $event): void {
            app(HealthMonitor::class)->recordQueueHeartbeat($event);
        });

        // Covers current notification jobs and future queued AI operations
        // without reading or attaching the serialized job payload.
        Queue::failing(function (JobFailed $event): void {
            app(ErrorReporter::class)->captureQueueFailure(
                exception: $event->exception,
                job: $event->job->resolveName(),
                connection: $event->connectionName,
                queue: $event->job->getQueue(),
            );
        });

        $this->configurePasswordDefaults();
        $this->configureRateLimiting();
        View::composer('admin.shell', AdminNavigationComposer::class);
    }

    protected function configurePasswordDefaults(): void
    {
        Password::defaults(static fn (): Password => Password::min(8));
    }

    /**
     * Configure named rate limiters for AI and heavy routes.
     * Defined in boot so they stay active when routes are cached.
     */
    protected function configureRateLimiting(): void
    {
        $identity = static function (Request $request): string {
            $userId = $request->user()?->id;

            return $userId !== null
                ? 'user:'.$userId
                : 'ip:'.$request->ip();
        };

        $shortWindowResponse = static fn (Request $request, array $headers) => response()->json([
            'message' => 'لقد وصلت إلى الحد المؤقت للطلبات. يرجى المحاولة مرة أخرى بعد قليل.',
            'code' => 'ai_rate_limit_short',
        ], 429, $headers);

        $dailyResponse = static fn (Request $request, array $headers) => response()->json([
            'message' => 'لقد وصلت إلى الحد المسموح به اليوم. يرجى المحاولة مرة أخرى غداً.',
            'code' => 'ai_rate_limit_daily',
        ], 429, $headers);

        $heavyShortWindowResponse = static function (Request $request, array $headers) use ($shortWindowResponse) {
            app(ErrorReporter::class)->captureRateLimit('hour', $request->user()?->id);

            return $shortWindowResponse($request, $headers);
        };

        $heavyDailyResponse = static function (Request $request, array $headers) use ($dailyResponse) {
            app(ErrorReporter::class)->captureRateLimit('day', $request->user()?->id);

            return $dailyResponse($request, $headers);
        };

        RateLimiter::for('ai-heavy', static function (Request $request) use ($identity, $heavyShortWindowResponse, $heavyDailyResponse): array {
            $key = $identity($request);

            return [
                Limit::perHour(10)
                    ->by('hour:'.$key)
                    ->response($heavyShortWindowResponse),
                Limit::perDay(40)
                    ->by('day:'.$key)
                    ->response($heavyDailyResponse),
            ];
        });

        RateLimiter::for('ai-light', static function (Request $request) use ($identity, $shortWindowResponse, $dailyResponse): array {
            $key = $identity($request);

            return [
                Limit::perMinute(20)
                    ->by('minute:'.$key)
                    ->response($shortWindowResponse),
                Limit::perDay(200)
                    ->by('day:'.$key)
                    ->response($dailyResponse),
            ];
        });

        RateLimiter::for('admin-login', static function (Request $request): Limit {
            $rawEmail = $request->input('email');
            $email = is_string($rawEmail) ? strtolower(trim($rawEmail)) : '';

            return Limit::perMinute(5)->by('admin-login:'.$email.'|'.$request->ip());
        });

        RateLimiter::for('landing-leads', static function (Request $request): Limit {
            return Limit::perMinute(5)->by('landing-leads:'.$request->ip());
        });

        RateLimiter::for('pdf', static function (Request $request): Limit {
            $userId = $request->user()?->id;
            if ($userId !== null) {
                return Limit::perMinute(20)->by('pdf:user:'.$userId);
            }

            return Limit::perMinute(20)->by('pdf:ip:'.$request->ip());
        });
    }
}
