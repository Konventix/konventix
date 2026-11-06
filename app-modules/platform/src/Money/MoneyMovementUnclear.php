<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 409 `money_movement_unclear`: the same movement (same key) already holds a
 * place in the token's ledger and has not been released, so it is in flight or
 * its outcome is unknown. Nothing is asked of the provider and nothing is
 * written; a person looks at the order (#743).
 */
final class MoneyMovementUnclear extends HttpException
{
    public readonly string $problemCode;

    public function __construct()
    {
        $this->problemCode = 'money_movement_unclear';

        parent::__construct(409, 'The same movement is already in flight or its outcome is unknown. Nothing was done; check the order before trying again.');
    }
}
