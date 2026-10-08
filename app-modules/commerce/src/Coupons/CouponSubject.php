<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

/**
 * What a priced line is *for*, as coupon targets see it (spec §4 "Cart and
 * order lines must know what they are for targeting"). A registration line
 * fills event and registration type from its `binding_context`; a product
 * line fills product, variant and the product's event, if it has one.
 * Plain ULIDs (ADR-0014) — nothing here is loaded from another module.
 */
final readonly class CouponSubject
{
    public function __construct(
        public ?string $eventId,
        public ?string $registrationTypeId,
        public ?string $productId,
        public ?string $variantId,
    ) {}
}
