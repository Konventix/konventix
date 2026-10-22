<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props for the `instance-version` block's Vue component:
 * exactly what a brand-facing page may show about the build (D-PLT-16) — the
 * prefix in the reader's language and `InstanceVersion::public()`, never the
 * patch level, the commit or the build date.
 */
#[TypeScript]
final class InstanceVersionResolvedData extends Data
{
    public function __construct(
        public readonly string $prefix,
        public readonly string $version,
    ) {}
}
