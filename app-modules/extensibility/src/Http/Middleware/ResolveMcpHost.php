<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Brands\BrandHostResolver;
use Konventix\Platform\Operators\OperatorContext;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * The MCP host names the operator (D-MCP-06). Every MCP and OAuth route sits
 * behind this: a request on any other host (a brand, the console, the API
 * host) 404s, so the same path on another host is nothing. Sets the operator
 * context and spatie's team id on EVERY request — process state an Octane
 * worker must never carry over from the previous request.
 *
 * The operator that owns the host is the *audience* of everything issued
 * here (ADR-0096): clients, codes and tokens are bound to it, and
 * `AuthenticateMcpToken` refuses one that was issued for another.
 */
final class ResolveMcpHost
{
    public const string ATTRIBUTE = 'konventix.mcp';

    public function __construct(private readonly BrandHostResolver $hosts) {}

    public function handle(Request $request, Closure $next): Response
    {
        // L6: the cached host set (read by `RestrictMcpHost`) answers a host that is nobody's MCP host
        // before any query is made, so a flood of arbitrary `Host` headers costs the database nothing.
        $sets = $request->attributes->get(RestrictMcpHost::SETS);

        abort_if(is_array($sets) && ! in_array($request->getHost(), $sets['mcp'], true), 404);

        $operator = $this->hosts->operatorForMcpHost($request->getHost());

        abort_if($operator === null, 404);

        $request->attributes->set(self::ATTRIBUTE, true);

        app(OperatorContext::class)->set($operator);
        app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());

        return $next($request);
    }
}
