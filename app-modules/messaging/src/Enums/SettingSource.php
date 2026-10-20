<?php

declare(strict_types=1);

namespace Konventix\Messaging\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a configurable value comes from, for the console's "whether, never
 * what" display (#562 D22; Identity's `ValueSource` is not imported,
 * ADR-0004): entered in the console, set in the environment, or not set.
 */
#[TypeScript]
enum SettingSource: string
{
    case Database = 'database';
    case Environment = 'environment';
    case None = 'none';
}
