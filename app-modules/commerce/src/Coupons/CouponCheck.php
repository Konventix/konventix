<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;

/**
 * `ValidateCouponCode`'s answer: the coupon and code a typed code reaches,
 * and why it may not be used, if it may not. Both are null only for
 * `Unknown` — a refusal that must not reveal which coupon a code belongs to.
 */
final readonly class CouponCheck
{
    public function __construct(
        public ?Coupon $coupon,
        public ?CouponCode $code,
        public ?CouponRefusal $refusal,
    ) {}

    /**
     * @phpstan-assert-if-true !null $this->coupon
     * @phpstan-assert-if-true !null $this->code
     * @phpstan-assert-if-true null $this->refusal
     */
    public function isValid(): bool
    {
        return $this->refusal === null && $this->coupon !== null && $this->code !== null;
    }
}
