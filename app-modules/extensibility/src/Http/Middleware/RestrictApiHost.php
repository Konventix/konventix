<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Models\Operator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The API host serves nothing but /v1 (ADR-0073): health probes, webhooks,
 * the entrance API and web pages all 404 there. Global, so it runs before
 * route matching and covers unmatched paths too.
 *
 * It must never make /up depend on Postgres (image smoke job runs without a
 * database; liveness probes use /up). So the set of API hosts is a per-worker
 * memo with a 10 s TTL (one query per worker per 10 s, not request data, so
 * Octane-safe), and a failure to load it FAILS OPEN: the request passes
 * unchanged. A removed or added api_host takes effect within 10 s.
 */
final class RestrictApiHost
{
    private const int TTL_SECONDS = 10;

    /** @var list<string>|null */
    private static ?array $hosts = null;

    private static int $loadedAt = 0;

    /** Test seam: replaces the database lookup. */
    private static ?Closure $loader = null;

    public static function flush(?Closure $loader = null): void
    {
        self::$hosts = null;
        self::$loadedAt = 0;
        self::$loader = $loader;
    }

    /**
     * Whether $host is an operator's API host, from the same memo; false when
     * the set cannot be loaded (fail open, like the middleware itself).
     */
    public static function isApiHost(string $host): bool
    {
        $hosts = (new self)->apiHosts();

        return $hosts !== null && in_array($host, $hosts, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();

        if ($path !== 'v1' && ! str_starts_with($path, 'v1/')) {
            abort_if(self::isApiHost($request->getHost()), 404);
        }

        return $next($request);
    }

    /**
     * @return list<string>|null null when the set cannot be loaded (fail open)
     */
    private function apiHosts(): ?array
    {
        $now = now()->getTimestamp();

        if (self::$hosts !== null && $now - self::$loadedAt < self::TTL_SECONDS) {
            return self::$hosts;
        }

        try {
            $loader = self::$loader ?? static fn (): array => Operator::query()
                ->whereNotNull('api_host')
                ->pluck('api_host')
                ->map(strval(...))
                ->all();

            /** @var list<string> $hosts */
            $hosts = array_values($loader());
        } catch (Throwable) {
            return null;
        }

        self::$hosts = $hosts;
        self::$loadedAt = $now;

        return $hosts;
    }
}
