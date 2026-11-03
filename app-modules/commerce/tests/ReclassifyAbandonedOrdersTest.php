<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\ReclassifyAbandonedOrders;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * D-CHK-07 (#649): the cart orders the grace sweep cancelled before 0.37.0
 * that were abandoned checkouts all along become `abandoned` — once, on
 * request, `--dry-run` first, and audited. On production that is exactly
 * VGZMSEGS, 9R1RC1KP, F92AZ4B3 and SCKQBH5G: abandoned Stripe checkouts,
 * one with four sessions.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-03 09:00:00'));
});

/**
 * A cart order the grace sweep cancelled on `$cancelledAt`: its cart
 * expired with its line still in it, and the given attempts.
 *
 * @param  list<array<string, mixed>>  $payments
 */
function reclassifyCancelledCheckout(array $payments = [['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired']], string $cancelledAt = '2026-11-01 23:40:00'): Order
{
    $cart = Cart::factory()->create(['status' => CartStatus::Expired]);
    CartLine::factory()->forCart($cart)->registration()->create();

    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'settles_id' => $cart->id,
        'request_key' => $cart->id,
        'status' => OrderStatus::Cancelled,
    ]);
    $cart->forceFill(['checked_out_order_id' => $order->id])->save();

    foreach ($payments as $attributes) {
        Payment::factory()->create(['order_id' => $order->id, 'failed_at' => now(), ...$attributes]);
    }

    DB::table('orders')->where('id', $order->id)->update(['updated_at' => Carbon::parse($cancelledAt)]);

    return $order->refresh();
}

it('lists the orders it would move on a dry run and changes nothing', function (): void {
    $this->withBrand();
    $order = reclassifyCancelledCheckout();

    $this->artisan('commerce:reclassify-abandoned-orders --dry-run')
        ->expectsOutputToContain($order->id)
        ->expectsOutputToContain('Dry run: 1 order(s) would move to abandoned; nothing was changed.')
        ->assertSuccessful();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($order->abandoned_at)->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', ReclassifyAbandonedOrders::AUDIT_ACTION)->count())->toBe(0);
});

it('moves the abandoned checkouts the sweep cancelled, audited, and a second run changes nothing', function (): void {
    $this->withBrand();
    // The production shapes: one session; four sessions in nine minutes; a
    // 24-hour session that only expired after the sweep.
    $one = reclassifyCancelledCheckout();
    $four = reclassifyCancelledCheckout([
        ['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired'],
        ['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired'],
        ['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired'],
        ['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired'],
    ]);
    $late = reclassifyCancelledCheckout([['status' => PaymentStatus::Pending]]);

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);

    $this->artisan('commerce:reclassify-abandoned-orders')
        ->expectsOutputToContain('Moved 3 order(s) to abandoned.')
        ->assertSuccessful();

    foreach ([$one, $four, $late] as $order) {
        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Abandoned)
            // From when the sweep cancelled it, so the retention counts
            // from then (D-CHK-06).
            ->and($order->abandoned_at?->toDateTimeString())->toBe('2026-11-01 23:40:00');
    }

    // Nothing announced again: the cancellation was reported when it
    // happened, and released what it had to then.
    Event::assertNotDispatched(OrderCancelled::class);
    Event::assertNotDispatched(OrderLineCancelled::class);

    $audits = DB::table('audit_log_entries')->where('action', ReclassifyAbandonedOrders::AUDIT_ACTION)->get();

    expect($audits->pluck('subject_id')->sort()->values()->all())->toBe(collect([$one->id, $four->id, $late->id])->sort()->values()->all())
        ->and($audits->pluck('actor_type')->unique()->all())->toBe(['system'])
        ->and(json_decode((string) $audits->first()->context, true)['previous_status'])->toBe('cancelled');

    $this->artisan('commerce:reclassify-abandoned-orders')
        ->expectsOutputToContain('Moved 0 order(s) to abandoned.')
        ->assertSuccessful();

    expect(DB::table('audit_log_entries')->where('action', ReclassifyAbandonedOrders::AUDIT_ACTION)->count())->toBe(3);
});

it('leaves every cancelled order alone that was more than an abandoned checkout', function (Closure $shape): void {
    $this->withBrand();
    $order = $shape();

    $this->artisan('commerce:reclassify-abandoned-orders')
        ->expectsOutputToContain('Moved 0 order(s) to abandoned.')
        ->assertSuccessful();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
})->with([
    'a real payment failure' => [fn (): Order => reclassifyCancelledCheckout([['status' => PaymentStatus::Failed, 'failure_reason' => 'async_payment_failed']])],
    'unapplied money' => [fn (): Order => reclassifyCancelledCheckout([['status' => PaymentStatus::Succeeded, 'received_at' => now()]])],
    'a bank transfer it waited for' => [fn (): Order => reclassifyCancelledCheckout([['provider' => SettlementAccount::PROVIDER_BANK_TRANSFER, 'status' => PaymentStatus::Expired, 'failure_reason' => null, 'external_id' => null]])],
    'an invoice' => [function (): Order {
        $order = reclassifyCancelledCheckout();
        Invoice::factory()->forOrder($order)->create();

        return $order;
    }],
    'a credit note' => [function (): Order {
        $order = reclassifyCancelledCheckout();
        CreditNote::factory()->create(['order_id' => $order->id]);

        return $order;
    }],
    'a registration that ended first (its line is gone)' => [function (): Order {
        $order = reclassifyCancelledCheckout();
        CartLine::withoutBrandScope()->where('cart_id', $order->settles_id)->delete();

        return $order;
    }],
    'a sale copied in from Eventula' => [function (): Order {
        $order = reclassifyCancelledCheckout();
        $order->forceFill(['legacy_source' => 'eventula'])->save();

        return $order;
    }],
    'a direct registration order' => [fn (): Order => Order::factory()->settles('registration', (string) str()->ulid())->cancelled()->create()],
]);
