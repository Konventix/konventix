<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

/**
 * One line as `CouponPricer` prices it (spec §5): the list unit net, the
 * quantity, the rate the caller already resolved (0 under §19 and reverse
 * charge), the price basis a coupon amount is read in (`gross` on every
 * cart line, ADR-0080; an invoice order's own display otherwise) and the
 * targeting subject. `key` is the caller's line id (a cart line id, an
 * order line position); `position` breaks ties (rules 4 and 6).
 */
final readonly class PricedLine
{
    /**
     * @param  numeric-string  $unitAmountNet
     * @param  numeric-string  $taxRate
     * @param  'gross'|'net'  $display
     */
    public function __construct(
        public string $key,
        public int $position,
        public string $unitAmountNet,
        public int $quantity,
        public string $taxRate,
        public string $display,
        public CouponSubject $subject,
    ) {}
}
