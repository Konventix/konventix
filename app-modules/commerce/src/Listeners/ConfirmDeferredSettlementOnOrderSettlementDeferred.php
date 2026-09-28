<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\IssueInvoiceAtPlacement;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * What a deferred start owes the payer (ADR-0071 point 5, spec §5): for a
 * bank transfer, the Rechnung at placement. Commerce reacting to its own
 * event, dispatched after `StartDeferredSettlement` commits — so the
 * pending payment and `settlement_due_on` are already visible here. Acts
 * on the order-level event only (a cart order's per-line
 * `OrderLineSettlementDeferred` is Registration's), so once per start.
 */
final class ConfirmDeferredSettlementOnOrderSettlementDeferred
{
    public function __construct(private readonly IssueInvoiceAtPlacement $issueAtPlacement) {}

    public function handle(OrderSettlementDeferred $event): void
    {
        if ($event->provider !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return;
        }

        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $this->issueAtPlacement->handle($order);
    }
}
