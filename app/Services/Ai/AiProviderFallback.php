<?php

namespace App\Services\Ai;

use App\Exceptions\AiRefusalException;
use App\Exceptions\AiTruncationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One-level provider fallback. Prevents OpenAI ↔ DeepInfra recursion when
 * both are unhealthy in the same job attempt.
 */
final class AiProviderFallback
{
    private static int $depth = 0;

    public static function isInFallback(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Execute a fallback closure while holding the shared fallback-depth guard,
     * preventing cross-provider bounce-back across HTTP and truncation fallbacks.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function runAsFallback(callable $callback): mixed
    {
        self::$depth++;
        try {
            return $callback();
        } finally {
            self::$depth--;
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $primary
     * @param  (callable(): T)|null  $secondary
     * @return T
     */
    public static function attempt(callable $primary, ?callable $secondary, string $warning): mixed
    {
        try {
            return $primary();
        } catch (AiTruncationException|AiRefusalException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if ($secondary === null || self::$depth > 0) {
                throw $exception;
            }

            return self::runAsFallback(static function () use ($secondary, $warning, $exception) {
                Log::warning($warning, ['error' => $exception->getMessage()]);

                return $secondary();
            });
        }
    }
}
