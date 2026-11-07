<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Money;

use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Platform\Data\MoneyLimitStatusData;
use Konventix\Platform\Money\MoneyReservation;

/** A ledger row held for one movement; ends once, whichever of the two comes first. */
final readonly class TokenMoneyReservation implements MoneyReservation
{
    public function __construct(private string $rowId, private MoneyLimitStatusData $status) {}

    public function status(): MoneyLimitStatusData
    {
        return $this->status;
    }

    public function confirm(): void
    {
        ApiTokenMoneyMovement::query()
            ->whereKey($this->rowId)
            ->where('status', ApiTokenMoneyMovement::RESERVED)
            ->update(['status' => ApiTokenMoneyMovement::CONFIRMED, 'confirmed_at' => now()]);
    }

    public function release(): void
    {
        ApiTokenMoneyMovement::query()
            ->whereKey($this->rowId)
            ->where('status', ApiTokenMoneyMovement::RESERVED)
            ->update(['status' => ApiTokenMoneyMovement::RELEASED, 'released_at' => now()]);
    }
}
