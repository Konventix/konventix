<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Konventix\Platform\Models\Operator;

/** Constants of the MCP host's OAuth server (ADR-0096). */
final class McpOAuth
{
    /** The one scope: use the MCP server with the approving person's rights. */
    public const string SCOPE = 'mcp:use';

    /** The issuer identifier (RFC 8414, RFC 9207): the operator's MCP origin. */
    public static function issuer(Operator $operator): string
    {
        return 'https://'.$operator->mcp_host;
    }

    /**
     * Does an RFC 8707 `resource` indicator name this operator's MCP server?
     * Only its endpoint (or the bare origin) does; anything else is another
     * resource, for which no token is issued here.
     */
    public static function isThisResource(mixed $resource, Operator $operator): bool
    {
        return is_string($resource) && in_array(rtrim($resource, '/'), [self::issuer($operator).'/mcp', self::issuer($operator)], true);
    }
}
