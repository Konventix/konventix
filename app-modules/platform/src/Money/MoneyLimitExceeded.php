<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Konventix\Platform\Data\MoneyLimitStatusData;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 403 `money_limit_exceeded`. An HttpException with a public `problemCode`, so
 * `ProblemRenderer` answers it as a coded problem; the numbers travel on
 * `$status` for the body.
 */
final class MoneyLimitExceeded extends HttpException
{
    public readonly string $problemCode;

    public function __construct(public readonly MoneyLimitStatusData $status)
    {
        $this->problemCode = 'money_limit_exceeded';

        parent::__construct(403, 'This token may not move that much money: the movement exceeds its money limit.');
    }
}
