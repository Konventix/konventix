<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * `StartDeferredSettlement`'s refusal under its row lock: the order stopped
 * being owed (a sweep cancelled it, a booking paid it) after the pay page
 * or the cart checkout had already checked. Its own class so those callers
 * can answer with the "no longer awaiting payment" refusal without
 * catching every `RuntimeException` a database error is too (final review
 * M3, #357).
 */
final class OrderNotAwaitingPaymentException extends RuntimeException
{
    public static function for(string $orderId, string $status): self
    {
        return new self(sprintf(
            'Order [%s] is not awaiting payment (status: %s); no deferred settlement can start.',
            $orderId,
            $status,
        ));
    }
}
