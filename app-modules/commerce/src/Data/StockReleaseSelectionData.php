<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;

/**
 * One product line of an order whose units were never handed out, and how
 * many of them go back to stock (#190). Whether the line belongs to the
 * order and the quantity fits is answered by `ReleaseOrderStock`, which can
 * see the order; this class only checks the shape at the edge.
 */
final class StockReleaseSelectionData extends Data
{
    public function __construct(
        #[Required, StringType, Ulid]
        public readonly string $orderLineId,

        #[Required, IntegerType, Min(1)]
        public readonly int $quantity,
    ) {}
}
