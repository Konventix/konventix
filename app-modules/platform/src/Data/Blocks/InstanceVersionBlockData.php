<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Blocks;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the `instance-version` block (D-PLT-18): only the words
 * in front of the version. The version itself is never stored — it is read
 * from {@see InstanceVersionResolvedData} at render time, so a deploy changes
 * what every footer shows without anyone editing a column.
 */
#[TypeScript]
final class InstanceVersionBlockData extends Data
{
    public function __construct(
        /** Printed before the version; null or blank reads the localized "Version". */
        #[Nullable, StringType, Max(30)]
        public readonly ?string $prefix = null,
    ) {}
}
