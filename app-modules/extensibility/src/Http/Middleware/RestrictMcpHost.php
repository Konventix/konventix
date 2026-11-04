<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP host serves MCP and its OAuth endpoints and nothing else
 * (D-MCP-06, AC "Der MCP-Host bedient nur MCP und OAuth"): the brand pages,
 * the console, `/v1`, webhooks and the health endpoints all 404 there.
 * Global, so it runs before route matching and covers unmatched paths.
 *
 * The set of MCP hosts is read together with the API hosts by
 * `RestrictApiHost` (one cached read per request, with its outage handling:
 * a failure to load the set fails OPEN, a bare-IP `/up` probe never reads it)
 * and handed over on the request. Failing open cannot expose anything: the
 * MCP routes refuse every host that is not an operator's MCP host
 * (`ResolveMcpHost`), and the brand and console routes refuse an unknown host.
 */
final class RestrictMcpHost
{
    /** Request attribute carrying `RestrictApiHost`'s host sets. */
    public const string SETS = 'konventix.host-sets';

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

    /** Test seam kept for the tests' readability: forgets the cached host sets. */
    public static function flush(): void
    {
        RestrictApiHost::flush();
    }

    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->path(), '/');
        $sets = $request->attributes->get(self::SETS);

        if (! in_array($path, self::PATHS, true) && is_array($sets)) {
            abort_if(in_array($request->getHost(), $sets['mcp'], true), 404);
        }

        return $next($request);
    }
}
