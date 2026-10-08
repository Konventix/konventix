<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use Konventix\Commerce\Enums\CouponRefusal;
use RuntimeException;

/**
 * A code that was valid on the confirm page can no longer be used at
 * placement (spec §6, §7): its last use went to another buyer under the
 * coupon → code lock, or it went invalid between the page and the click.
 * The order is not placed; `CartController::checkout()` sends the buyer back
 * to the cart with the code and the reason — nobody is charged more than
 * the confirm page showed.
 *
 * `couponCode`, not `code`: `Exception::$code` is the int error code.
 */
final class CouponRefusedException extends RuntimeException
{
    public function __construct(
        public readonly string $couponCode,
        public readonly CouponRefusal $refusal,
    ) {
        parent::__construct(sprintf('Coupon code [%s] was refused at checkout: %s.', $couponCode, $refusal->value));
    }
}
