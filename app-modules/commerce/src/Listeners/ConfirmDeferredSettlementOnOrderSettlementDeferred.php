<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\IssueInvoiceAtPlacement;
use Konventix\Commerce\Actions\SendSettlementInstructions;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Throwable;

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
 * Queued, after commit, five tries with a growing backoff (#373): a failure
 * while issuing used to be lost for good — the payer's reload takes the
 * idempotent path and raises no event. Retrying is safe: the open invoice
 * of the order is reused (`IssueInvoiceAtPlacement`, ADR-0048), so a repeat
 * run never issues a second Rechnung, and a run that finds the invoice
 * unsealed stays silent exactly like the first. When all tries are spent the
 * failure lands in `failed_jobs` and the log, where an operator sees it.
 *
 * Commerce reacting to its own event, dispatched after
 * `StartDeferredSettlement` commits — so the pending payment and
 * `settlement_due_on` are already visible here. Acts on the order-level
 * event only (a cart order's per-line `OrderLineSettlementDeferred` is
 * Registration's), so once per start; an idempotent repeat of `start`
 * emits nothing and so mails nothing.
 */
final class ConfirmDeferredSettlementOnOrderSettlementDeferred implements ShouldQueue
{
    /** Dispatch only once `StartDeferredSettlement`'s transaction has committed. */
    public bool $afterCommit = true;

    public int $tries = 5;

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly SettlementInstructions $instructions,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function failed(OrderSettlementDeferred $event, Throwable $exception): void
    {
        Log::error('Deferred settlement confirmation failed for good; the payer got no placement invoice or confirmation.', [
            'order_id' => $event->orderId,
            'provider' => $event->provider,
            'exception' => $exception->getMessage(),
        ]);
    }

    public function handle(OrderSettlementDeferred $event): void
    {
        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $system = $this->dispatcher->as(Actor::system('commerce:settlement-deferred'));

        if ($event->provider === SettlementAccount::PROVIDER_ON_SITE) {
            $system->dispatch(SendSettlementInstructions::class, $order, SendSettlementInstructions::CONFIRM_ON_SITE);

            return;
        }

        if ($event->provider !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return;
        }

        $hadInvoice = $this->instructions->openInvoiceOf($order) !== null;
        /** @var Invoice|null $invoice */
        $invoice = $system->dispatch(IssueInvoiceAtPlacement::class, $order);

        // Fresh, or not sealed yet: `SendInvoiceMail` sends the confirmation
        // with the PDF once `GenerateInvoiceDocument` has archived it.
        if ($invoice !== null && (! $hadInvoice || $invoice->document_path === null)) {
            return;
        }

        $system->dispatch(SendSettlementInstructions::class, $order, SendSettlementInstructions::CONFIRM_BANK_TRANSFER);
    }
}
