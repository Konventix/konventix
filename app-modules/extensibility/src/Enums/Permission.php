<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ManageApiTokens = 'extensibility.manage-api-tokens';

    /** D-MCP: list and block the OAuth clients of the operator's MCP server. */
    case ManageMcpClients = 'extensibility.manage-mcp-clients';

    public static function operatorOnly(): array
    {
        return [self::ManageApiTokens, self::ManageMcpClients];
    }
}
