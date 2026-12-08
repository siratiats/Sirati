<?php

namespace App\Services\Ai;

use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * HTTP-layer transport & retry configuration for AI provider calls.
 *
 * - Reuses a process-wide Guzzle {@see CurlHandler} ({@see CurlFactory}) so
 *   queued workers keep HTTP/2 + TLS connections, ALPN sessions, and DNS cache
 *   warm across retries, fallbacks, and consecutive jobs (`Http::fake()` sits
 *   above `$this->handler` in {@see PendingRequest::buildHandlerStack()} so
 *   stubbed tests never touch the network).
 * - Negotiates HTTP/2 over TLS when libcurl supports it (`version => '2.0'`)
 *   and enables `TCP_NODELAY` + `TCP_KEEPALIVE`.
 * - Absorbs transient 429 / 5xx / connection errors inside a wall-clock budget
 *   so the DeepInfra/OpenAI fallback still has a window inside the job timeout.
 */
final class AiHttpRetry
{
    public const TIMES = AiTimeouts::HTTP_RETRY_TIMES;

    public const BASE_DELAY_MS = 500;

    public const MAX_DELAY_MS = AiTimeouts::HTTP_MAX_DELAY_MS;

    /**
     * Idle cURL handles retained across OpenAI, Anthropic, and DeepInfra origins.
     */
    public const MAX_IDLE_HANDLES = 8;

    private static ?CurlHandler $sharedCurlHandler = null;

    public static function configure(
        PendingRequest $request,
        int $budgetSeconds = AiTimeouts::HTTP_BUDGET_SECONDS,
        int $attemptTimeoutSeconds = 30,
    ): PendingRequest {
        $deadlineNs = hrtime(true) + max(1, $budgetSeconds) * 1_000_000_000;

        if (\function_exists('curl_init')) {
            $request->setHandler(self::sharedCurlHandler());
        }

        $transportOptions = self::transportOptions();
        if ($transportOptions !== []) {
            $request->withOptions($transportOptions);
        }

        return $request->retry(
            times: self::TIMES,
            sleepMilliseconds: function (int $attempt, Throwable $exception) use ($deadlineNs): int {
                $sleep = self::sleepMilliseconds($attempt, $exception);
                $remainingMs = (int) max(0, ($deadlineNs - hrtime(true)) / 1_000_000);

                return min($sleep, $remainingMs);
            },
            when: function (Throwable $exception) use ($deadlineNs, $attemptTimeoutSeconds): bool {
                if (! self::shouldRetry($exception)) {
                    return false;
                }

                $remainingSeconds = ($deadlineNs - hrtime(true)) / 1_000_000_000;

                return $remainingSeconds >= $attemptTimeoutSeconds;
            },
            throw: true,
        );
    }

    /**
     * First-class Guzzle & allow-listed cURL options for persistent HTTP/2 AI calls.
     *
     * @return array<string, mixed>
     */
    public static function transportOptions(): array
    {
        $options = [];

        if (self::supportsHttp2()) {
            $options['version'] = '2.0';
        }

        $curl = [];
        if (\defined('CURLOPT_TCP_KEEPALIVE')) {
            $curl[\CURLOPT_TCP_KEEPALIVE] = 1;
        }
        if (\defined('CURLOPT_TCP_NODELAY')) {
            $curl[\CURLOPT_TCP_NODELAY] = 1;
        }
        if (\defined('CURLOPT_DNS_CACHE_TIMEOUT')) {
            $curl[\CURLOPT_DNS_CACHE_TIMEOUT] = 300;
        }

        if ($curl !== []) {
            $options['curl'] = $curl;
        }

        return $options;
    }

    public static function supportsHttp2(): bool
    {
        if (
            ! \function_exists('curl_version')
            || ! \defined('CURL_VERSION_HTTP2')
            || ! \defined('CURL_SSLVERSION_TLSv1_2')
        ) {
            return false;
        }

        $info = \curl_version();

        return \is_array($info)
            && isset($info['version'], $info['features'])
            && \is_string($info['version'])
            && \is_int($info['features'])
            && \version_compare($info['version'], '7.34.0', '>=')
            && (($info['features'] & \CURL_VERSION_HTTP2) !== 0)
            && (! \defined('CURL_VERSION_SSL') || (($info['features'] & \CURL_VERSION_SSL) !== 0));
    }

    public static function sharedCurlHandler(): CurlHandler
    {
        return self::$sharedCurlHandler ??= new CurlHandler([
            'handle_factory' => new CurlFactory(self::MAX_IDLE_HANDLES),
        ]);
    }

    public static function shouldRetry(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->response?->status();

        return $status === 429 || ($status !== null && $status >= 500 && $status <= 599);
    }

    public static function sleepMilliseconds(int $attempt, Throwable $exception): int
    {
        $fromHeader = self::retryAfterMilliseconds($exception);
        if ($fromHeader !== null) {
            return min($fromHeader, self::MAX_DELAY_MS);
        }

        return min(self::BASE_DELAY_MS * max(1, $attempt), self::MAX_DELAY_MS);
    }

    private static function retryAfterMilliseconds(Throwable $exception): ?int
    {
        if (! $exception instanceof RequestException) {
            return null;
        }

        $header = $exception->response?->header('Retry-After');
        if (! is_string($header) || $header === '') {
            return null;
        }

        if (is_numeric($header)) {
            return max(0, (int) $header) * 1000;
        }

        $timestamp = strtotime($header);

        return $timestamp === false ? null : max(0, ($timestamp - time()) * 1000);
    }
}
