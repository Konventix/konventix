<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One flag of a LAN details bitset (D-PUB-01, #757): its value in the
 * standard and its English label, which the console shows through `$t()`.
 */
#[TypeScript]
final class LanDetailOptionData extends Data
{
    public function __construct(
        public readonly int $value,
        public readonly string $label,
    ) {}
}
