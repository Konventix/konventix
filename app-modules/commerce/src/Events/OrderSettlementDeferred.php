<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * The payer chose a deferred provider for this order (ADR-0071 point 3):
 * it holds its quota and its seat and waits for a person to book the
 * money. **Registration consumes this** for a `settles_type: registration`
 * order and records `settlement_deferred_via`; a cart order's registrations
 * learn it from `OrderLineSettlementDeferred` instead, exactly as with
 * `OrderPaid` / `OrderLineSettled`.
 *
 * Emitted once per start, never for an idempotent repeat. `dueOn` is a
 * calendar date (`Y-m-d`) for a bank transfer and an invoice, null at the
 * entrance.
 *
 * ADR-0091 point 2 (#619): an invoice chosen at checkout is a deferred route
 * without an account — `provider` is `invoice`, `settlementAccountId` null
 * and `dueOn` the Rechnung's due date. Registration does not read the
 * account id.
 */
final readonly class OrderSettlementDeferred
{
    public function __construct(
        public string $orderId,
        public string $brandId,
        public string $settlesType,
        public string $settlesId,
        public string $provider,
        public ?string $settlementAccountId,
        public ?string $dueOn,
    ) {}
}
