<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's counts, aligned to the card's buckets. */
#[TypeScript]
final class DashboardCountSeriesData extends Data
{
    /** @param list<int> $values */
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly array $values,
    ) {}
}
