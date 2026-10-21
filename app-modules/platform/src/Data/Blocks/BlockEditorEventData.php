<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One event a block editor may point at, as the console's event sources
 * name it (`Operators\ConsoleEventSources`).
 */
#[TypeScript]
final class BlockEditorEventData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandId,
    ) {}
}
