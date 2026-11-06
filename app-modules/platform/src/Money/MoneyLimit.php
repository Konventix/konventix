<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

/**
 * The per-token money limit (#743), as a contract so that Commerce can ask it
 * without importing Extensibility (ADR-0004).
 *
 * `reserve()` is called by the Action that reaches the money, after the amount
 * is computed and before the provider is called. It either returns a
 * reservation or throws `MoneyLimitExceeded` having changed nothing. Only an
 * API token is limited; a person and the system pass. In a dry run it answers
 * the same and writes nothing.
 */
interface MoneyLimit
{
    /** @throws MoneyLimitExceeded */
    public function reserve(MoneyMovement $movement): MoneyReservation;
}
