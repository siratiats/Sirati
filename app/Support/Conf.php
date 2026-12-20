<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * Runtime typed configuration reader (layer 2 of the fail-closed boundary).
 *
 * Reads from `config()` only — never `env()` — so it remains completely safe
 * after `php artisan config:cache`. Never logs configuration values.
 */
final class Conf
{
    /** @var array<string, true> */
    private static array $loggedMissingKeys = [];

    public static function requiredString(string $key, string $feature, string $env): string
    {
        $value = config($key);
        if (! is_string($value) || trim($value) === '') {
            FailClosed::unavailable($feature, $env);
        }

        return trim($value);
    }

    public static function positiveInt(string $key, string $feature, string $env): int
    {
        $value = config($key);
        if (! is_int($value) || $value <= 0) {
            FailClosed::unavailable($feature, $env);
        }

        return $value;
    }

    public static function quota(string $key, string $feature, string $env): ?int
    {
        $value = config($key);
        if ($value === null) {
            if (FailClosed::allowsMissingConfiguration()) {
                return null;
            }

            self::logMissingOnce($key, $feature, $env);

            return 0;
        }

        if (! is_int($value) || $value < 0) {
            FailClosed::unavailable($feature, $env);
        }

        return $value;
    }

    public static function switch(string $key, string $feature, string $env, bool $closed): bool
    {
        $value = config($key);
        if ($value === null) {
            if (FailClosed::allowsMissingConfiguration()) {
                return ! $closed;
            }

            self::logMissingOnce($key, $feature, $env);

            return $closed;
        }

        if (! is_bool($value)) {
            FailClosed::unavailable($feature, $env);
        }

        return $value;
    }

    public static function resetLoggedKeysForTesting(): void
    {
        self::$loggedMissingKeys = [];
    }

    private static function logMissingOnce(string $key, string $feature, string $env): void
    {
        if (isset(self::$loggedMissingKeys[$key])) {
            return;
        }

        self::$loggedMissingKeys[$key] = true;

        // Log the key only; configuration values may contain credentials.
        Log::critical($feature.' unavailable: required configuration is missing or invalid.', [
            'configuration' => $env,
            'environment' => app()->environment(),
        ]);
    }
}
