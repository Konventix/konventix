<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Renaming a saved view (D-RES-03): the name is all there is to change, the
 * view itself is saved again as a new preset.
 */
#[TypeScript]
final class PlanViewPresetRenameData extends Data
{
    public function __construct(
        #[Required, StringType, Min(1), Max(80)]
        public readonly string $name,
    ) {}
}
