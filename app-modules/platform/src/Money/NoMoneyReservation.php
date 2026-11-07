<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Konventix\Platform\Data\MoneyLimitStatusData;

/** The reservation of a movement no limit applies to, and of a dry run (nothing is written). */
final readonly class NoMoneyReservation implements MoneyReservation
{
    public function __construct(private MoneyLimitStatusData $status) {}

    public function status(): MoneyLimitStatusData
    {
        return $this->status;
    }

    public function confirm(): void {}

    public function release(): void {}
}
