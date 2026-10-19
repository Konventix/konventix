<?php

declare(strict_types=1);

namespace Konventix\Identity\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Which layer decided a switch (#533, ADR-0082): a brand override, the
 * operator's setting, or the configuration default.
 */
#[TypeScript]
enum SwitchSource: string
{
    case Brand = 'brand';
    case Operator = 'operator';
    case Config = 'config';
}
