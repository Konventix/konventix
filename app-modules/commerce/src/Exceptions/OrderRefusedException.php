<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * A domain refusal of an order write (#744): the order is in the wrong state,
 * has no payment, the pick is not refundable, the input cannot be applied. The
 * message is a sentence written for the person asking, and **nothing was
 * changed** when it is thrown.
 *
 * Why a type of its own instead of any `RuntimeException`: the token API used
 * to answer every `RuntimeException` as a 422 carrying `getMessage()`. A
 * `QueryException` is a `RuntimeException` too, so a database failure after the
 * provider had paid reported "invalid input" with SQL text, and idempotency
 * stored that answer for 24 hours. A controller now turns exactly this type
 * into a 422 and lets everything else take the 500 path (or, once money may
 * have moved, `RefundOutcomeUnclearException`).
 *
 * `$field` is the request member the sentence belongs to, where the endpoint
 * has one (`amount` for a booking); null means the resource (`order`).
 */
class OrderRefusedException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    public static function because(string $message, ?string $field = null): self
    {
        return new self($message, $field);
    }
}
