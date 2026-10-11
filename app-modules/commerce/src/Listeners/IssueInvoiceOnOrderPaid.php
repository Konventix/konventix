<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Actions\MarkInvoicePaid;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Documents\InvoiceWithholding;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * ADR-0048: a paid order gets a Rechnung the moment it is paid. Registered
 * against `OrderPaid` in `CommerceServiceProvider::registerListeners()` —
 * before this, only an invoice-settled registration order (issued at
 * placement by `PlaceOrderFromSettlementRequest`) produced a document; a
 * card-paid registration and every cart order (ADR-0047) got none.
 *
 * `OrderPaid` is emitted from inside `RecordPaymentSuccess::settleOrder()`'s
 * own `DB::transaction()`, so this listener — and the nested transaction
 * `IssueInvoice` opens — join it: a rollback there rolls this back too.
 * `GenerateInvoiceDocument` is already dispatched `afterCommit()`, so the
 * ZUGFeRD archive and the mail only ever happen once the money is
 * genuinely recorded.
 *
 * Guard order matters: an order that no longer exists (impossible in
 * practice, but a replayed event should not blow up on it) is a no-op; a
 * legacy order settled outside this instance (#295) is logged and skipped;
 * one that already has an invoice — issued open at placement for a bank
 * transfer (ADR-0071 point 5) or for an `invoice`-settled order — is
 * marked paid through `MarkInvoicePaid` (spec 2026-09-24 §4.3), never
 * re-issued and never re-rendered, and a replayed `OrderPaid` finds it
 * paid already. Only then do the withholding rules apply: one with no
 * `billing_party` predates ADR-0048 or was booked manually with no billing
 * information — logged, not guessed at; one whose gross exceeds
 * `GermanVat::requiresBillingAddress()`'s ceiling and whose billing party
 * carries no postal address (#4) is withheld the same way — an issued
 * invoice can never be corrected in place (ADR-0031), so "issue it, then
 * fix the address" is not an option the way it would be for an ordinary
 * data error. Those rules live in `Documents\InvoiceWithholding`, shared
 * with `IssueInvoiceAtPlacement`.
 */
final class IssueInvoiceOnOrderPaid
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly OperatorSettings $operatorSettings,
        private readonly InvoiceWithholding $withholding,
        private readonly SettlementInstructions $instructions,
    ) {}

    public function handle(OrderPaid $event): void
    {
        $order = Order::withoutBrandScope()->whereKey($event->orderId)->with('lines')->first();

        if ($order === null) {
            return;
        }

        // #295: a sale settled outside this instance never draws a number
        // (ADR-0031, ADR-0058). Logged and left alone, so a replay does
        // not blow up; IssueInvoice refuses it too.
        if ($order->isLegacy()) {
            Log::info('Order settled outside this instance; no invoice is issued.', [
                'order_id' => $order->id,
                'brand_id' => $event->brandId,
                'legacy_source' => $order->legacy_source,
            ]);

            return;
        }

        $payment = Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('status', PaymentStatus::Succeeded)
            ->latest('received_at')
            ->first();

        $paid = new PaymentSnapshotData(
            paidAt: $event->paidAt,
            provider: $event->settlementMethod,
            paymentReference: $payment === null ? null : ($payment->reference ?? $payment->external_id),
            method: $payment?->method?->value,
        );
        $system = $this->dispatcher->as(Actor::system('commerce:order-paid'));

        // Spec 2026-09-24 §4.3: an invoice issued open — a bank transfer's
        // at placement (ADR-0071 point 5) or an `invoice`-settled order's —
        // is marked paid, never re-issued (ADR-0048: one per order) and
        // never re-rendered (ADR-0031). A replayed `OrderPaid` finds it
        // paid already and changes nothing.
        $open = $this->instructions->openInvoiceOf($order);

        if ($open !== null) {
            $system->dispatch(MarkInvoicePaid::class, $open, $paid);

            return;
        }

        // Any other invoice of the order (already paid — a replay, or a
        // reversed order's first payment) is the one per order; brand-pinned
        // (ADR-0010).
        $hasInvoice = Invoice::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('brand_id', $order->brand_id)
            ->exists();

        if ($hasInvoice) {
            return;
        }

        $reason = $this->withholding->reasonFor($order);

        if ($reason === InvoiceWithholding::NO_BILLING_PARTY) {
            Log::warning('Order paid with no billing party; skipping invoice issuance.', [
                'order_id' => $order->id,
                'brand_id' => $event->brandId,
            ]);

            return;
        }

        // #4: withheld rather than issued incomplete (ADR-0031);
        // `OrderAdminController::addBillingAddress()` is the retrofit.
        if ($reason === InvoiceWithholding::POSTAL_ADDRESS_REQUIRED) {
            Log::warning('Order paid over the small-amount invoice threshold with no billing address; withholding invoice issuance.', [
                'order_id' => $order->id,
                'brand_id' => $event->brandId,
            ]);

            return;
        }

        /** @var BillingPartyData $party InvoiceWithholding returned no NO_BILLING_PARTY, so it is set. */
        $party = $order->billing_party;

        $seller = $this->operatorSettings->sellerForBrand($event->brandId);

        $system->dispatch(
            IssueInvoice::class,
            $order,
            $party,
            $seller,
            termsDays: 0,
            paid: $paid,
        );
    }
}
