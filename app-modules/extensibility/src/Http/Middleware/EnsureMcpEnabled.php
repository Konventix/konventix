<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * The operator's MCP switch (D-MCP-06): off — and it is off by default, on
 * every operator, until someone turns it on — the host answers every MCP and
 * OAuth request with one clear refusal, authenticated or not. 403 rather than
 * 503: a decision, not "try again later". Nothing is issued, redeemed or
 * served while it is off; tokens already issued stay stored and work again
 * when the switch comes back on.
 */
final class EnsureMcpEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $operator = app(OperatorContext::class)->current();

        if ($operator === null || ! app(OperatorSettings::class)->mcpEnabled($operator)) {
            return new JsonResponse([
                'error' => 'mcp_disabled',
                'error_description' => 'The operator has not enabled the MCP server on this host.',
            ], 403);
        }

        return $next($request);
    }
}
