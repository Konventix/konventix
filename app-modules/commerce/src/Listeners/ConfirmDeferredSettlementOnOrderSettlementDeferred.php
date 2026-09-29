<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\IssueInvoiceAtPlacement;
use Konventix\Commerce\Actions\SendSettlementInstructions;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementInstructions;

/**
 * What a deferred start owes the payer (ADR-0071 point 5, spec §5):
 *
 * - at the entrance: the on-site confirmation, now;
 * - by transfer: the Rechnung at placement, then the confirmation. A
 *   freshly issued invoice (or one whose archive is still being rendered)
 *   sends the confirmation from `SendInvoiceMail` once its PDF is sealed —
 *   one mail, with the PDF — so this listener stays silent then. It sends
 *   the confirmation itself when the invoice is held for a missing address
 *   (reference = order reference), when no invoice is issued at all (an
 *   ADR-0057 repayment on an order whose invoice is already paid), or when
 *   the open invoice already existed with its document (a payer who
 *   switched away and back).
 *
 * The mail goes only after issuing: an issuing failure propagates out of
 * the listener and no half-true "pay to …" mail is sent.
 *
 * Commerce reacting to its own event, dispatched after
 * `StartDeferredSettlement` commits — so the pending payment and
 * `settlement_due_on` are already visible here. Acts on the order-level
 * event only (a cart order's per-line `OrderLineSettlementDeferred` is
 * Registration's), so once per start; an idempotent repeat of `start`
 * emits nothing and so mails nothing.
 */
final class ConfirmDeferredSettlementOnOrderSettlementDeferred
{
    public function __construct(
        private readonly IssueInvoiceAtPlacement $issueAtPlacement,
        private readonly SendSettlementInstructions $mails,
        private readonly SettlementInstructions $instructions,
    ) {}

    public function handle(OrderSettlementDeferred $event): void
    {
        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        if ($event->provider === SettlementAccount::PROVIDER_ON_SITE) {
            $this->mails->confirmOnSite($order);

            return;
        }

        if ($event->provider !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return;
        }

        $hadInvoice = $this->instructions->openInvoiceOf($order) !== null;
        $invoice = $this->issueAtPlacement->handle($order);

        // Fresh, or not sealed yet: `SendInvoiceMail` sends the confirmation
        // with the PDF once `GenerateInvoiceDocument` has archived it.
        if ($invoice !== null && (! $hadInvoice || $invoice->document_path === null)) {
            return;
        }

        $this->mails->confirmBankTransfer($order);
    }
}
