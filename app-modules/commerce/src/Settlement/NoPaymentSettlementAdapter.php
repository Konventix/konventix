<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use LogicException;

/**
 * The `none` route (spec §8, D-CPN-12): an order a coupon took to €0 has
 * nothing to collect, but it is still paid — `OrderPaid` and
 * `OrderLineSettled` must fire exactly as for any other order, or a free
 * registration line would never confirm.
 *
 * So it gets a `Payment` like every other order: `openPayment()` writes the
 * pending 0.00 row, and `PlaceOrderFromCart` settles it at once through
 * `RecordPaymentSuccess`, the one success path (ADR-0039). This class writes
 * the row and nothing else; settling it is an Action's job (the arch rule
 * forbids resolving an authorizing Action from outside `src/Actions`).
 *
 * Registered for `none` so everything that resolves an adapter off a
 * payment's provider — a whole refund (`RefundOrder`), the sweep's probe —
 * finds one.
 */
final class NoPaymentSettlementAdapter implements SettlementAdapter
{
    /**
     * `SettlementAccount::PROVIDER_NONE`, reachable for controllers, which
     * may not name a model class (the authorization guard in tests/Unit/ArchitectureTest.php).
     */
    public const string PROVIDER = SettlementAccount::PROVIDER_NONE;

    /**
     * The pending `none` row of a €0 order — the one already written when a
     * retried checkout comes back for the same order.
     */
    public function openPayment(Order $order): Payment
    {
        if (bccomp((string) $order->total_gross, '0', 2) !== 0) {
            throw new LogicException("Order [{$order->id}] costs {$order->total_gross}; only a €0 order settles without a provider.");
        }

        $existing = Payment::withoutBrandScope()
            ->where('order_id', $order->getKey())
            ->where('provider', SettlementAccount::PROVIDER_NONE)
            ->where('status', PaymentStatus::Pending)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $payment = new Payment([
            'order_id' => $order->getKey(),
            'settlement_account_id' => null,
            'provider' => SettlementAccount::PROVIDER_NONE,
            'status' => PaymentStatus::Pending,
            'amount' => '0.00',
            'currency' => $order->currency,
            'external_id' => null,
        ]);
        // brand_id from the order, not ambient context (ADR-0010).
        $payment->forceFill(['brand_id' => $order->brand_id])->save();

        return $payment;
    }

    public function markOrderPaid(
        string $accountId,
        Order $order,
        string $amountPaid,
        string $currency,
        string $settlementMethod,
    ): Order {
        throw new LogicException('A €0 order is settled at placement by PlaceOrderFromCart, never booked through an adapter.');
    }

    public function refund(
        string $accountId,
        Order $order,
        string $amount,
        string $currency,
    ): ?string {
        // Nothing was collected, so nothing moves back and no provider gives
        // a reference (#247).
        return null;
    }
}
