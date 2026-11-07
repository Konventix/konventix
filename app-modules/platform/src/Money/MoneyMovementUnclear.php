<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 409 `money_movement_unclear`: the same movement (same key) already holds a
 * place in the token's ledger and has not been released, so it is in flight or
 * its outcome is unknown. Nothing is asked of the provider and nothing is
 * written; a person looks at the order (#743). Also the answer when a refund
 * may have moved money and Konventix cannot tell (`afterProviderWasAsked()`, #744).
 */
final class MoneyMovementUnclear extends HttpException
{
    public readonly string $problemCode;

    public function __construct(string $message = 'The same movement is already in flight or its outcome is unknown. Nothing was done; check the order before trying again.')
    {
        $this->problemCode = 'money_movement_unclear';

        parent::__construct(409, $message);
    }

    /**
     * The provider was asked and the answer was lost, or the books failed after
     * it answered (#744): the money may have moved. A fixed sentence, never the
     * cause; the cause is in the log. Not "nothing was done", because it may
     * have been.
     */
    public static function afterProviderWasAsked(): self
    {
        return new self('The refund may have gone through at the payment provider, but its outcome is not known here. Do not send it again; check the order and the provider\'s dashboard first.');
    }
}
