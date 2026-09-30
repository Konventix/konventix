<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A door checkpoint as a select option on the Devices tab.
 */
#[TypeScript]
final class CheckpointOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}
}
