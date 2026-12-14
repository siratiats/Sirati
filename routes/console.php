<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('fcm:clean-tokens')->weekly();

// Aggregate Saudi jobs every 3 hours with automatic taxonomy matching
Schedule::command('jobs:aggregate-saudi')
    ->everyThreeHours()
    ->withoutOverlapping();

// Delete jobs older than 30 days every night to keep server storage lean
Schedule::command('jobs:prune-expired --days=30')
    ->dailyAt('03:00')
    ->withoutOverlapping();

// Unpublish active jobs whose external ATS links permanently return 404/410
Schedule::command('jobs:check-dead-links --limit=150')
    ->dailyAt('03:30')
    ->withoutOverlapping();

// Dispatch smart daily notifications based on user activity, timezone & job preferences.
// Registered only here; every 15 minutes so a user is reached soon after their quiet hours end.
Schedule::command('notifications:plan-daily')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Freeze expired Pro document vaults (after 3-day billing grace), send 30d/7d warnings,
// and permanently auto-delete files after 365 days of inactivity.
Schedule::command('vault:prune-expired')
    ->dailyAt('04:00')
    ->withoutOverlapping();
