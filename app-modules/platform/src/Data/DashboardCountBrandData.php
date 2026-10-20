<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's row of a count-trend card's breakdown: its count and the card's optional extra figure. */
#[TypeScript]
final class DashboardCountBrandData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly int $count,
        public readonly ?int $extra,
    ) {}
}
