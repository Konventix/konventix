<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * ADR-0071 schema: a deferred provider's row carries its plain `details`,
 * an order carries the transfer's due day, and "this order awaits a
 * deferred settlement" is one query every sweep and gauge shares.
 */
it('stores a bank transfer row with plain, readable details', function (): void {
    $this->withBrand();

    $account = SettlementAccount::factory()->bankTransfer(10)->create();

    expect($account->fresh()->details)->toMatchArray([
        'account_holder' => 'SXLAN e.V.',
        'iban' => 'DE89370400440532013000',
        'payment_window_days' => 10,
    ]);

    // Plain on purpose (ADR-0071 point 6): an IBAN is printed on every invoice.
    expect((string) DB::table('settlement_accounts')->where('id', $account->id)->value('details'))
        ->toContain('DE89370400440532013000');
});

it('names both deferred providers in one list', function (): void {
    expect(SettlementAccount::DEFERRED_PROVIDERS)->toBe(['bank_transfer', 'on_site']);
});

it('finds exactly the orders with a pending deferred payment', function (): void {
    $this->withBrand();

    $awaiting = Order::factory()->create(['status' => OrderStatus::Pending]);
    deferredPendingPayment($awaiting);

    $hosted = Order::factory()->create(['status' => OrderStatus::Pending]);
    Payment::factory()->create(['order_id' => $hosted->id, 'provider' => 'stripe']);

    $superseded = Order::factory()->create(['status' => OrderStatus::Pending]);
    deferredPendingPayment($superseded, SettlementAccount::PROVIDER_ON_SITE)
        ->forceFill(['status' => PaymentStatus::Expired])->save();

    expect(Order::query()->awaitingDeferredSettlement()->pluck('id')->all())->toBe([$awaiting->id])
        ->and(Order::query()->notAwaitingDeferredSettlement()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$hosted->id, $superseded->id])->sort()->values()->all())
        ->and($awaiting->pendingDeferredPayment()?->provider)->toBe('bank_transfer')
        ->and($hosted->pendingDeferredPayment())->toBeNull()
        ->and($superseded->pendingDeferredPayment())->toBeNull();
});

it('keeps the settlement due day as a calendar date', function (): void {
    $this->withBrand();

    $order = Order::factory()->create(['settlement_due_on' => '2026-10-05']);

    expect($order->fresh()->settlement_due_on?->toDateString())->toBe('2026-10-05');
});
