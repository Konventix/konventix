<?php

declare(strict_types=1);

namespace Konventix\Identity\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a configurable value came from, for the console's "whether, never
 * what" display (ADR-0058's rule): entered in the console and stored in the
 * database, set in the environment, or not set at all.
 */
#[TypeScript]
enum ValueSource: string
{
    case Database = 'database';
    case Environment = 'environment';
    case None = 'none';
}
