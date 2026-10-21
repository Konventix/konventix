<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;

/**
 * One line of the console's handover and how many of its units go out now
 * (F5d). Whether the line belongs to the order and the quantity fits what is
 * left is answered by `HandOverLines`, which can see the order and the
 * credits; this class only checks the shape at the edge.
 */
final class HandOverLineData extends Data
{
    public function __construct(
        #[Required, StringType, Ulid]
        public readonly string $orderLineId,

        #[Required, IntegerType, Min(0), Max(100000)]
        public readonly int $quantity,
    ) {}
}
