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
 * The MCP host serves MCP and its OAuth endpoints and nothing else
 * (D-MCP-06, AC "Der MCP-Host bedient nur MCP und OAuth"): the brand pages,
 * the console, `/v1`, webhooks and the health endpoints all 404 there.
 * Global, so it runs before route matching and covers unmatched paths.
 *
 * Built like `RestrictApiHost` and for the same reasons: the set of MCP hosts
 * is cached under `BrandCache`'s global version (a change of an operator's
 * `mcp_host` bumps it through `InvalidateBrandCache`), a bare-IP `/up` probe
 * never reads the set, and a failure to load the set fails OPEN — the
 * request passes unchanged. Failing open cannot expose anything: the MCP
 * routes themselves refuse every host that is not an operator's MCP host
 * (`ResolveMcpHost`), and the brand and console routes refuse an unknown host.
 */
final class RestrictMcpHost
{
    private const int TTL_SECONDS = 600;

    /** The only paths an MCP host answers. */
    private const array PATHS = [
        'mcp',
        '.well-known/oauth-protected-resource',
        '.well-known/oauth-protected-resource/mcp',
        '.well-known/oauth-authorization-server',
        '.well-known/oauth-authorization-server/mcp',
        'oauth/register',
        'oauth/token',
        'oauth/revoke',
        'oauth/authorize',
    ];

    /** How long a failed load is remembered (#383 pattern), so a hanging database is asked once. */
    private const int FAILURE_TTL_SECONDS = 30;

    private static ?int $failedUntil = null;

    /** Test seam: replaces the database lookup. */
    private static ?Closure $loader = null;

    public static function flush(?Closure $loader = null): void
    {
        self::$loader = $loader;
        self::$failedUntil = null;

        app(BrandCache::class)->bumpGlobal();
    }

    public static function isMcpHost(string $host): bool
    {
        $hosts = (new self)->mcpHosts();

        return $hosts !== null && in_array($host, $hosts, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->path(), '/');

        if (! in_array($path, self::PATHS, true) && ! self::isProbeRequest($request, $path)) {
            abort_if(self::isMcpHost($request->getHost()), 404);
        }

        return $next($request);
    }

    private static function isProbeRequest(Request $request, string $path): bool
    {
        return $path === 'up'
            && filter_var(trim($request->getHost(), '[]'), FILTER_VALIDATE_IP) !== false;
    }

    /**
     * @return list<string>|null null when the set cannot be loaded (fail open)
     */
    private function mcpHosts(): ?array
    {
        if (self::$failedUntil !== null && time() < self::$failedUntil) {
            return null;
        }

        try {
            $loader = self::$loader ?? static fn (): array => Operator::query()
                ->whereNotNull('mcp_host')
                ->pluck('mcp_host')
                ->map(strval(...))
                ->all();

            /** @var array{hosts: list<string>|null} $cached */
            $cached = app(BrandCache::class)->rememberGlobal(
                'mcp-hosts',
                static function () use ($loader): array {
                    try {
                        return ['hosts' => array_values($loader())];
                    } catch (Throwable) {
                        return ['hosts' => null];
                    }
                },
                static fn (array $value): int => $value['hosts'] === null ? self::FAILURE_TTL_SECONDS : self::TTL_SECONDS,
            );

            if ($cached['hosts'] === null) {
                self::$failedUntil = time() + self::FAILURE_TTL_SECONDS;
            }

            return $cached['hosts'];
        } catch (Throwable) {
            self::$failedUntil = time() + self::FAILURE_TTL_SECONDS;

            return null;
        }
    }
}
