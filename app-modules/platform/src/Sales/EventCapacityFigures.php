<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * What `EventCapacity::forEvent()` answers (D-EVT-16): the seats taken and
 * the seats the event can sell at all. `total` is above zero by contract — an
 * event without a ceiling has no figures, and the contract answers null
 * instead of a zero total.
 */
final readonly class EventCapacityFigures
{
    public function __construct(
        public int $taken,
        public int $total,
    ) {}

    /**
     * The share of seats taken as a whole percent, rounded down and capped at
     * 100, so "100" means every seat is gone and never a rounding of 99.6. A
     * total below one (a contract breach) reads 0 rather than dividing by it.
     */
    public function percentTaken(): int
    {
        if ($this->total < 1) {
            return 0;
        }

        return min(100, intdiv(max(0, $this->taken) * 100, $this->total));
    }
}
