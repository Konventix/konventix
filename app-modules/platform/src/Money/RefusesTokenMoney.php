<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Data\MoneyLimitStatusData;

/**
 * The limit when no module provides one: a token has none, so it moves
 * nothing. Extensibility rebinds `MoneyLimit` to the real one; this default
 * keeps the rule closed if that module is ever absent.
 */
final class RefusesTokenMoney implements MoneyLimit
{
    public function reserve(MoneyMovement $movement): MoneyReservation
    {
        if ($movement->actor->type !== ActorType::ApiToken) {
            return new NoMoneyReservation(MoneyLimitStatusData::unlimited($movement->cents));
        }

        throw new MoneyLimitExceeded(new MoneyLimitStatusData(true, false, 0, 0, $movement->cents, 0, 0));
    }
}
