<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lets the brand cache and the guest page cache fail open (0.24.0): when the
 * evictable cache instance cannot be reached, a reader computes its value
 * from the database and a write is skipped, instead of every brand request
 * answering 500.
 *
 * A failed call opens a short breaker ({@see BACKOFF_SECONDS}): until it
 * closes, this process does not ask the instance again, so a request does
 * not pay the connect timeout (`REDIS_CONNECT_TIMEOUT` × the `cache`
 * connection's retries) once per cached reader. The first request after it
 * closes probes again.
 *
 * `cache.unavailable` is logged at most once per {@see REPORT_EVERY_SECONDS}
 * per process, with how many failures it stands for.
 *
 * The state is static on purpose: it is a per-process fact about a backend —
 * two timestamps and a counter, the same for every request and brand of the
 * worker — and holds nothing of any request, so it cannot leak one request
 * into the next under Octane.
 *
 * Only an unreachable backend is caught (phpredis' `RedisException` and
 * `RedisClusterException`, Predis' `ConnectionException`); anything else a
 * store throws, and anything the caller's own computation throws, still
 * propagates.
 */
final class CacheOutage
{
    public const int BACKOFF_SECONDS = 5;

    public const int REPORT_EVERY_SECONDS = 60;

    /** @var list<string> class names, by string: Predis is not installed, phpredis may not be */
    private const array UNREACHABLE = [
        'RedisException',
        'RedisClusterException',
        'Predis\Connection\ConnectionException',
    ];

    private static float $downUntil = 0.0;

    private static float $reportedAt = 0.0;

    private static int $suppressed = 0;

    /**
     * Runs `$attempt` against the cache; answers `$fallback()` when the cache
     * is known to be down or turns out to be.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $attempt
     * @param  Closure(): TValue  $fallback
     * @return TValue
     */
    public static function attempt(string $operation, Closure $attempt, Closure $fallback): mixed
    {
        if (self::isDown()) {
            return $fallback();
        }

        try {
            return $attempt();
        } catch (Throwable $exception) {
            if (! self::isUnreachable($exception)) {
                throw $exception;
            }

            self::markDown($operation, $exception);

            return $fallback();
        }
    }

    public static function isDown(): bool
    {
        return self::clock() < self::$downUntil;
    }

    public static function isUnreachable(Throwable $exception): bool
    {
        foreach (self::UNREACHABLE as $class) {
            if (is_a($exception, $class)) {
                return true;
            }
        }

        return false;
    }

    /** For tests: forget the breaker and the report clock. */
    public static function reset(): void
    {
        self::$downUntil = 0.0;
        self::$reportedAt = 0.0;
        self::$suppressed = 0;
    }

    /** The application clock, so a test can travel past the breaker. */
    private static function clock(): float
    {
        return (float) now()->format('U.u');
    }

    private static function markDown(string $operation, Throwable $exception): void
    {
        $now = self::clock();
        self::$downUntil = $now + self::BACKOFF_SECONDS;

        if ($now - self::$reportedAt < self::REPORT_EVERY_SECONDS) {
            self::$suppressed++;

            return;
        }

        Log::warning('cache.unavailable', [
            'store' => (string) config('cache.brand_store'),
            'operation' => $operation,
            'exception' => $exception::class,
            'message' => $exception->getMessage(),
            'suppressed' => self::$suppressed,
            'retry_after_s' => self::BACKOFF_SECONDS,
        ]);

        self::$reportedAt = $now;
        self::$suppressed = 0;
    }
}
