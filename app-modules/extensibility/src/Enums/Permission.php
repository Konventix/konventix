<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Enums;

use Konventix\Platform\Permissions\DeclaresOperatorOnlyCapabilities;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum Permission: string implements DeclaresOperatorOnlyCapabilities
{
    case ManageApiTokens = 'extensibility.manage-api-tokens';

    public static function operatorOnly(): array
    {
        return [self::ManageApiTokens];
    }
}
