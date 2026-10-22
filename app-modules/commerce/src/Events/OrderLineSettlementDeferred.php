<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * The deferred twin of `OrderLineSettled` (ADR-0071 point 3): one per
 * `registration`-kind line of a **cart** order whose payer chose a deferred
 * provider. `orderRequestKey` is the order's own `request_key`, as on
 * `OrderLineSettled`. **Registration consumes this.** For an invoice chosen
 * at checkout (#619) `provider` is `invoice` and `settlementAccountId` null,
 * as on the order-level event.
 */
final readonly class OrderLineSettlementDeferred
{
    public function __construct(
        public string $orderId,
        public string $brandId,
        public string $kind,
        public string $refId,
        public string $orderRequestKey,
        public string $provider,
        public ?string $settlementAccountId,
        public ?string $dueOn,
    ) {}
}
