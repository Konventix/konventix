<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Fulfillment\PaidHandoverLines;
use Konventix\Commerce\Fulfillment\PickupCodes;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OrderLineSettlements;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\MovesMoney;

/**
 * The webhook-side settlement transition (ADR-0039), shared by every PSP
 * adapter: mark the payment succeeded, and mark its order paid unless a
 * previous attempt already did. Idempotent under a row lock — providers
 * retry notifications, and an offline payer's webhook may race the return
 * page's re-fetch; replays must converge on one `OrderPaid`, ever.
 *
 * All reads escape BrandScope explicitly (ADR-0010): this runs on the
 * stateless api surface, where no brand is resolved from the host.
 *
 * Dispatched as a named system actor by the webhooks and the reconciliation
 * sweep (ADR-0015); BookPayment, the expiry sweeps, the deferred-settlement
 * booking and PlaceOrderFromCart (a €0 order's `none` payment) call
 * handle() from inside their own Action.
 */
final class RecordPaymentSuccess implements AuthorizesRows, AuthorizingAction, MovesMoney
{
    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment): Payment {
            $locked = Payment::withoutBrandScope()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === PaymentStatus::Succeeded) {
                return $locked;
            }

            $locked->forceFill([
                'status' => PaymentStatus::Succeeded,
                // A booking by a person (BookPayment) states when the money
                // arrived; every PSP success is "now".
                'received_at' => $locked->received_at ?? now(),
                'failure_reason' => null,
                'failed_at' => null,
            ])->save();

            event(new PaymentReceived(
                paymentId: $locked->id,
                orderId: $locked->order_id,
                brandId: $locked->brand_id,
                amount: $locked->amount,
                currency: $locked->currency,
                settlementMethod: $locked->provider,
                externalReference: $locked->external_id,
                receivedAt: $locked->received_at->toIso8601String(),
                settlementAccountId: $locked->settlement_account_id,
                paymentMethod: $locked->method?->value,
            ));

            $this->settleOrder($locked);

            return $locked->refresh();
        });
    }

    /**
     * A second successful attempt against an already-paid order records the
     * payment but must not re-emit `OrderPaid` — Registration confirmed on
     * the first one, and the duplicate money is an operator refund case,
     * not a second confirmation.
     *
     * A `payment_reversed` order settles exactly like a pending one
     * (ADR-0057 point 3): the receivable revived, and this is the money
     * coming back — by the pay link, the door POS or a bank transfer. Each
     * of them ends in `OrderPaid` with nothing new to teach downstream.
     *
     * A `cancelled` order is the mirror case (ADR-0057 point 9, #6): the
     * checkout-grace sweep called the order off and the money moved anyway.
     * That is a domain fact, not a log line — `PaymentUnapplied` records it
     * so the operator sees it beside the reversals and decides. Still a
     * warning too, and still a 2xx to the provider: refusing the webhook
     * would only make it retry.
     */
    private function settleOrder(Payment $payment): void
    {
        $order = Order::withoutBrandScope()
            ->whereKey($payment->order_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($order->status !== OrderStatus::Pending && $order->status !== OrderStatus::PaymentReversed) {
            Log::warning('Payment succeeded for an order that cannot be settled; recording it unapplied.', [
                'order_id' => $order->id,
                'provider' => $payment->provider,
                'order_status' => $order->status->value,
            ]);

            $this->announceUnapplied($order, $payment);

            return;
        }

        $order->forceFill([
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
        ])->save();

        // F5b (D-COM-24): the goods of a pickup order are now `paid` — the
        // first step of their handover — in this same transaction.
        app(PaidHandoverLines::class)->mark($order);

        // F5c (D-COM-22): and it has its pickup code from this moment, never
        // before — the same transaction, so a paid pickup order without a
        // code cannot exist. A repaid order keeps the one it had.
        app(PickupCodes::class)->assign($order);

        // ADR-0071: the order is paid, so a transfer, door payment or booking the
        // payer was waiting on is no longer awaited. Left pending, it
        // would read as money still owed in every deferred view.
        Payment::withoutBrandScope()
            ->where('order_id', $order->id)
            ->whereKeyNot($payment->id)
            ->where('status', PaymentStatus::Pending->value)
            ->whereIn('provider', SettlementAccount::PERSON_SETTLED_PROVIDERS)
            ->update(['status' => PaymentStatus::Expired->value]);

        event(new OrderPaid(
            orderId: $order->id,
            brandId: $order->brand_id,
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            amountPaid: $payment->amount,
            currency: $payment->currency,
            paidAt: $order->paid_at->toIso8601String(),
            settlementMethod: $payment->provider,
            settlementAccountId: $payment->settlement_account_id,
        ));

        app(OrderLineSettlements::class)->emitFor($order, $payment);
    }

    /**
     * ADR-0057 point 9's "unapplied": money that arrived for an order that
     * was called off. Deliberately not emitted for an order that is
     * already `paid` — that one got what it was owed, and a duplicate
     * payment against it is an ordinary refund case the operator sees on
     * the order itself.
     */
    private function announceUnapplied(Order $order, Payment $payment): void
    {
        // An abandoned checkout (D-CHK-01) was called off unpaid exactly as a
        // cancelled order was: late money for it is unapplied money too.
        if (! $order->status->isCalledOff()) {
            return;
        }

        event(new PaymentUnapplied(
            paymentId: $payment->id,
            orderId: $order->id,
            brandId: $order->brand_id,
            amount: (string) $payment->amount,
            currency: $payment->currency,
            provider: $payment->provider,
            settlementAccountId: $payment->settlement_account_id,
            receivedAt: $payment->received_at?->toIso8601String() ?? now()->toIso8601String(),
        ));
    }
}
