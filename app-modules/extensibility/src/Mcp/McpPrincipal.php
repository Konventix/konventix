<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who is calling the MCP server (D-MCP-04): the person who approved the
 * client — the real `Authenticatable` user, so every capability check answers
 * exactly as it does for that person in the console — plus the OAuth client
 * and access token the call came through, for audit and rate limits.
 */
final readonly class McpPrincipal
{
    public function __construct(
        public Authenticatable $user,
        public string $clientId,
        public string $clientName,
        public string $tokenId,
    ) {}

    public function userId(): string
    {
        return (string) $this->user->getAuthIdentifier();
    }
}
