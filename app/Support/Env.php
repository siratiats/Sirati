<?php

namespace App\Support;

use Illuminate\Support\Env as LaravelEnv;

/**
 * Typed, fail-closed environment loader for config/*.php files.
 *
 * Reads raw values from Laravel's Env repository so string tokens like "false",
 * "(null)", or "(empty)" are never pre-cast before validation. Every failure
 * throws MalformedEnv with the variable key only — never the value.
 *
 * Safe with `php artisan config:cache`: config files call these helpers at
 * cache build time and store plain PHP scalars/nulls in the cached array.
 */
final class Env
{
    public static function raw(string $key): mixed
    {
        return LaravelEnv::getRepository()->get($key);
    }

    public static function string(string $key): ?string
    {
        $value = self::normalized($key);
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw MalformedEnv::forKey($key);
        }

        return $value;
    }

    public static function stringOrDefault(string $key, string $default): string
    {
        return self::string($key) ?? $default;
    }

    public static function positiveInt(string $key, int $default): int
    {
        return self::nullablePositiveInt($key) ?? $default;
    }

    public static function nullablePositiveInt(string $key): ?int
    {
        $value = self::normalized($key);
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match('/\A[1-9]\d*\z/', $value) !== 1) {
            throw MalformedEnv::forKey($key);
        }

        $parsed = (int) $value;
        if ((string) $parsed !== $value) {
            throw MalformedEnv::forKey($key);
        }

        return $parsed;
    }

    public static function nullableInt(string $key): ?int
    {
        $value = self::normalized($key);
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match('/\A(0|[1-9]\d*)\z/', $value) !== 1) {
            throw MalformedEnv::forKey($key);
        }

        $parsed = (int) $value;
        if ((string) $parsed !== $value) {
            throw MalformedEnv::forKey($key);
        }

        return $parsed;
    }

    public static function nullableBool(string $key): ?bool
    {
        $value = self::normalized($key);
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw MalformedEnv::forKey($key);
        }

        return match (strtolower($value)) {
            '1', 'true', 'on', 'yes' => true,
            '0', 'false', 'off', 'no' => false,
            default => throw MalformedEnv::forKey($key),
        };
    }

    public static function nullableFloat(string $key, float $min = -INF, float $max = INF): ?float
    {
        $value = self::normalized($key);
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match('/\A-?\d+(\.\d+)?\z/', $value) !== 1) {
            throw MalformedEnv::forKey($key);
        }

        $parsed = (float) $value;
        if (! is_finite($parsed) || $parsed < $min || $parsed > $max) {
            throw MalformedEnv::forKey($key);
        }

        return $parsed;
    }

    private static function normalized(string $key): mixed
    {
        $value = self::raw($key);
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || in_array(strtolower($trimmed), ['null', '(null)', 'empty', '(empty)'], true)) {
                return null;
            }

            return $trimmed;
        }

        return $value;
    }
}
