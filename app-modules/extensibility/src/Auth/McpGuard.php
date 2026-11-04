<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Auth;

use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Guard;

/**
 * The `mcp` guard (ADR-0096): holds the user `AuthenticateMcpToken` resolved
 * from a verified OAuth access token for this request and nothing else — no
 * session, no cookie, no fallback. A distinct guard from `api` and `web`, so
 * a session can never authenticate an MCP call, nor an MCP token a console
 * route. Rebuilt per request under Octane.
 */
final class McpGuard implements Guard
{
    use GuardHelpers;

    public function user()
    {
        return $this->user;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function validate(array $credentials = []): bool
    {
        return false;
    }
}
