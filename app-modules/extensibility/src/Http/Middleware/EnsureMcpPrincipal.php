<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Extensibility\Http\Problems\ApiProblem;
use Konventix\Extensibility\Mcp\McpPrincipal;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of the `mcp-v1` group: the group runs `/v1` controllers on
 * behalf of an MCP caller, so it refuses any request that did not come
 * through `AuthenticateMcpToken` — nothing but the MCP endpoint's tool
 * dispatch can ever enter it, whatever route a future change attaches it to.
 */
final class EnsureMcpPrincipal
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get(AuthenticateMcpToken::PRINCIPAL) instanceof McpPrincipal) {
            throw new ApiProblem(401, 'invalid_token', 'No authenticated MCP caller.');
        }

        return $next($request);
    }
}
