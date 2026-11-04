<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Http\Request;
use Konventix\Platform\Models\Operator;

/**
 * The verifier until an authorization server exists: every token is refused.
 */
final class RejectingTokenVerifier implements McpTokenVerifier
{
    public function verify(Request $request, Operator $operator): ?McpPrincipal
    {
        return null;
    }
}
