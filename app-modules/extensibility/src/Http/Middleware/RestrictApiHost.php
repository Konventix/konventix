<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Operator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The API host serves nothing but /v1 (ADR-0073): health probes, webhooks,
 * the entrance API and web pages all 404 there. Global, so it runs before
 * route matching and covers unmatched paths too.
 *
 * It must never make /up depend on Postgres or Valkey (the image smoke job
 * runs with neither; liveness probes use /up). The set of API hosts is cached
 * under `BrandCache`'s global version (0.24.2 B13): a change of an operator's
 * `api_host` bumps it (`InvalidateBrandCache`), so it takes effect on the next
 * request. `BrandCache` fails open when the instance is unreachable, and any
 * failure to load the set (the database included) FAILS OPEN too: the request
 * passes unchanged. `/up` addressed by bare IP (kubelet probes) never reads the
 * set at all, so a hanging Valkey cannot stall a probe.
 */
final class RestrictApiHost
{
    private const int TTL_SECONDS = 600;

    /** How long a failed load is remembered (#383), so a hanging database is asked once, not by every probe. */
    private const int FAILURE_TTL_SECONDS = 30;

    /** In-process memo of the failure, for when the cache cannot hold it either. */
    private static ?int $failedUntil = null;

    /** Test seam: replaces the database lookup. */
    private static ?Closure $loader = null;

    public static function flush(?Closure $loader = null): void
    {
        self::$loader = $loader;
        self::$failedUntil = null;

        app(BrandCache::class)->bumpGlobal();
    }

    /**
     * Whether $host is an operator's API host, from the same cached set;
     * false when the set cannot be loaded (fail open, like the middleware).
     */
    public static function isApiHost(string $host): bool
    {
        $hosts = (new self)->hostSets()['api'] ?? null;

        return $hosts !== null && in_array($host, $hosts, true);
    }

    /**
     * Whether $host is an operator's MCP host (D-MCP-06), from the SAME cached
     * set as the API hosts — one cache read per request answers both questions.
     */
    public static function isMcpHost(string $host): bool
    {
        $hosts = (new self)->hostSets()['mcp'] ?? null;

        return $hosts !== null && in_array($host, $hosts, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();

        if (! self::isProbeRequest($request, $path)) {
            $sets = $this->hostSets();
            // Handed to RestrictMcpHost on this request, so the MCP host check costs no second read.
            $request->attributes->set(RestrictMcpHost::SETS, $sets);

            if ($path !== 'v1' && ! str_starts_with($path, 'v1/')) {
                abort_if($sets !== null && in_array($request->getHost(), $sets['api'], true), 404);
            }
        }

        return $next($request);
    }

    /**
     * A kubelet probe addresses the pod by IP, and an API host is a DNS name:
     * `/up` on a bare IP can never be the API host, so it skips the set (and
     * with it the Valkey read, whose connect and read timeouts, with retries,
     * can exceed the 5 s probe timeout when Valkey hangs rather than refuses).
     */
    private static function isProbeRequest(Request $request, string $path): bool
    {
        return $path === 'up'
            && filter_var(trim($request->getHost(), '[]'), FILTER_VALIDATE_IP) !== false;
    }

    /**
     * @return array{api: list<string>, mcp: list<string>}|null null when the sets cannot be loaded (fail open)
     */
    private function hostSets(): ?array
    {
        if (self::$failedUntil !== null && time() < self::$failedUntil) {
            return null;
        }

        try {
            $loader = self::$loader ?? static fn (): array => Operator::query()
                ->whereNotNull('api_host')
                ->pluck('api_host')
                ->map(strval(...))
                ->all();

            /** @var array{hosts: list<string>|null, mcp?: list<string>} $cached */
            $cached = app(BrandCache::class)->rememberGlobal(
                'api-hosts',
                static function () use ($loader): array {
                    try {
                        return [
                            'hosts' => array_values($loader()),
                            'mcp' => Operator::query()->whereNotNull('mcp_host')->pluck('mcp_host')->map(strval(...))->values()->all(),
                        ];
                    } catch (Throwable) {
                        // Cached for a short while as "unknown", so the next probes skip the connect timeout.
                        return ['hosts' => null];
                    }
                },
                static fn (array $value): int => $value['hosts'] === null ? self::FAILURE_TTL_SECONDS : self::TTL_SECONDS,
            );

            if ($cached['hosts'] === null) {
                self::$failedUntil = time() + self::FAILURE_TTL_SECONDS;

                return null;
            }

            return ['api' => $cached['hosts'], 'mcp' => $cached['mcp'] ?? []];
        } catch (Throwable) {
            self::$failedUntil = time() + self::FAILURE_TTL_SECONDS;

            return null;
        }
    }
}
