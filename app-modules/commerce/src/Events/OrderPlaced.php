<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * An order was created from a settlement request (SPEC.md "Public
 * contract"). Scalars only (ADR-0004).
 */
final readonly class OrderPlaced
{
    public function __construct(
        public string $orderId,
        public string $brandId,
        public string $settlesType,
        public string $settlesId,
        public string $totalNet,
        public string $totalGross,
        public string $currency,
        public string $placedAt,
        /**
         * The provider the order was placed for, where the placing path
         * knows it (`PlaceOrderFromCart`, ADR-0071): a deferred one means
         * the payer hears from the deferred confirmation instead of the
         * hosted "pay now" one. Null from paths that choose later.
         */
        public ?string $settlementProvider = null,
    ) {}
}
