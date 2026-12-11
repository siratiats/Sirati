<?php

use App\Http\Middleware\SetRequestLanguage;
use App\Support\ApiErrorText;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('jobs:sync-sheet')
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground();

        $schedule->command('analyses:prune-guests')
            ->daily()
            ->withoutOverlapping()
            ->runInBackground();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Server text follows the app language (#12).
        $middleware->api(prepend: [SetRequestLanguage::class]);
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'admin.headers' => \App\Http\Middleware\AdminSecurityHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Integration::handles($exceptions);
        $exceptions->respond(fn ($response, Throwable $exception, Request $request) => ApiErrorText::localize($response, $exception, $request));
    })->create();
