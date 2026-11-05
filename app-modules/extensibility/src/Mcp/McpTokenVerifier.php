<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Http\Request;
use Konventix\Platform\Models\Operator;

/**
 * Turns the request's bearer token into a principal, or null for anything
 * that is not a currently valid access token issued for THIS operator's MCP
 * host: unknown, expired, revoked, signed for another client or operator,
 * wrong scope, user gone or locked. One answer for all of them.
 */
interface McpTokenVerifier
{
    public function verify(Request $request, Operator $operator): ?McpPrincipal;
}
