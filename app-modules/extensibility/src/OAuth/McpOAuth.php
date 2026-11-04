<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

/** Constants of the MCP host's OAuth server (ADR-0096). */
final class McpOAuth
{
    /** The one scope: use the MCP server with the approving person's rights. */
    public const string SCOPE = 'mcp:use';
}
