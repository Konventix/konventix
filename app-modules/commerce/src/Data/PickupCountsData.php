<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\PickupProgress;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How many pickup orders stand at each step (F5d), over the orders the
 * console's current search matches — the numbers on the status filter.
 * `open` is everything with a unit left (paid + prepared + partial), `all`
 * adds the done ones.
 */
#[TypeScript]
final class PickupCountsData extends Data
{
    public function __construct(
        public readonly int $all,
        public readonly int $open,
        public readonly int $paid,
        public readonly int $prepared,
        public readonly int $partial,
        public readonly int $done,
    ) {}

    /**
     * @param  iterable<PickupProgress>  $progresses  one per order
     */
    public static function ofProgresses(iterable $progresses): self
    {
        $count = [
            PickupProgress::Paid->value => 0,
            PickupProgress::Prepared->value => 0,
            PickupProgress::PartiallyHandedOver->value => 0,
            PickupProgress::Done->value => 0,
        ];

        foreach ($progresses as $progress) {
            $count[$progress->value]++;
        }

        $open = $count['paid'] + $count['prepared'] + $count['partial'];

        return new self(
            all: $open + $count['done'],
            open: $open,
            paid: $count['paid'],
            prepared: $count['prepared'],
            partial: $count['partial'],
            done: $count['done'],
        );
    }
}
