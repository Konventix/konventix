<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\PaymentWindow;

/**
 * ADR-0081 (#438): before this, a pending order without any payment row
 * stayed off the clock only because its brand offered no hosted checkout
 * — a fact read afresh on every sweep. The clock now reads the order, so
 * every such order gets the record of what it was waiting for: a pending
 * `manual` payment, booked by a person like any other. The brand answer is
 * read once, here, at migration time, and frozen. Idempotent: an order that
 * already has a payment row is never touched.
 *
 * Dry count for the operator, to run on staging before deploy: the same
 * `Order` query below with `->count()` in place of `->each(...)`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $hostedBrandIds = app(PaymentWindow::class)->brandIdsOfferingHostedCheckout();
        $written = 0;

        Order::withoutBrandScope()
            ->where('status', OrderStatus::Pending)
            ->whereNotIn('brand_id', $hostedBrandIds)
            ->whereNotExists(fn ($payments) => $payments->select(DB::raw('1'))->from('payments')->whereColumn('payments.order_id', 'orders.id'))
            ->whereNotExists(fn ($invoices) => $invoices->select(DB::raw('1'))->from('invoices')->whereColumn('invoices.order_id', 'orders.id'))
            ->orderBy('id')
            ->each(function (Order $order) use (&$written): void {
                $payment = new Payment([
                    'order_id' => $order->id,
                    'settlement_account_id' => null,
                    'provider' => SettlementAccount::PROVIDER_MANUAL,
                    'status' => PaymentStatus::Pending,
                    'amount' => $order->total_gross,
                    'currency' => $order->currency,
                    'external_id' => null,
                ]);
                $payment->forceFill(['brand_id' => $order->brand_id])->save();
                $written++;
            });

        Log::info('ADR-0081 backfill: pending manual payments written for orders waiting for a person.', ['count' => $written]);
    }

    public function down(): void
    {
        //
    }
};
