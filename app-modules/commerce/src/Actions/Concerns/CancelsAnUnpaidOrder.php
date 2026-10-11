<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * The parts of cancelling a still-unpaid order that `WithdrawRegistrationPayable`
 * (the registration ended) and `CancelUnpaidOrder` (an operator gave the order
 * up, #442) share: the cancellation credit note where a Rechnung exists, the
 * expiry of the order's pending person-settled payment rows, and the events
 * reported once the transaction has committed. The callers differ in which
 * orders they accept, what happens to the cart and the reason they report.
 */
trait CancelsAnUnpaidOrder
{
    /**
     * A credit note corrects an *invoice* (ADR-0031); an order without one
     * has no document to correct (see `CancelOrderForUnpaidReversal`).
     */
    private function creditNoteForCancelled(Order $order, IssueCreditNote $issueCreditNote): ?CreditNote
    {
        $invoiced = Invoice::withoutBrandScope()
            ->where('brand_id', $order->brand_id)
            ->where('order_id', $order->id)
            ->exists();

        return $invoiced
            ? $issueCreditNote->handle($order, IssueCreditNote::REASON_CANCELLATION)
            : null;
    }

    /**
     * Pending transfer, door and manual-booking rows go with the order. A
     * hosted checkout session already in flight is not touched here; money
     * arriving late for it is `PaymentUnapplied` (ADR-0081).
     */
    private function expirePersonSettledPayments(Order $order): void
    {
        Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->where('status', PaymentStatus::Pending->value)
            ->whereIn('provider', SettlementAccount::PERSON_SETTLED_PROVIDERS)
            ->update(['status' => PaymentStatus::Expired->value]);
    }

    /**
     * `OrderCancelled`, then (when asked) one `OrderLineCancelled` per line
     * that sells something, to be dispatched by the caller after commit.
     *
     * @param  iterable<OrderLine>  $lines
     * @return list<object>
     */
    private function cancellationEventsFor(
        Order $order,
        string $reasonCode,
        ?string $cancelledByUserId,
        ?CreditNote $creditNote,
        iterable $lines = [],
    ): array {
        $cancelledAt = now()->toIso8601String();

        $events = [new OrderCancelled(
            orderId: $order->id,
            brandId: $order->brand_id,
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            cancelledByUserId: $cancelledByUserId,
            reasonCode: $reasonCode,
            creditNoteId: $creditNote?->id,
            cancelledAt: $cancelledAt,
        )];

        foreach ($lines as $line) {
            $events[] = new OrderLineCancelled(
                orderId: $order->id,
                brandId: $order->brand_id,
                kind: (string) $line->settles_kind,
                refId: (string) $line->settles_ref,
                orderRequestKey: $order->request_key,
                reasonCode: $reasonCode,
                cancelledByUserId: $cancelledByUserId,
                cancelledAt: $cancelledAt,
            );
        }

        return $events;
    }
}
