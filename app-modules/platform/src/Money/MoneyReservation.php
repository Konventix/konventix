<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Konventix\Platform\Data\MoneyLimitStatusData;

/**
 * The room a movement holds in the limit between the check and the outcome.
 *
 * The caller ends it exactly one way: `confirm()` once the money moved (or may
 * have; an unclear outcome keeps its reservation), `release()` only when the
 * provider definitely refused and nothing moved. Both are idempotent.
 */
interface MoneyReservation
{
    public function status(): MoneyLimitStatusData;

    public function confirm(): void;

    public function release(): void;
}
