<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\DisconnectSettlementAccount;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\ExpireRegistrationOrders;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;

/**
 * ADR-0071 point 7: no sweep cancels a deferred order. The sixty-minute
 * reservation logic never applies once a deferred payment is pending, the
 * payer-facing deadline is the transfer's due day (or none), and the
 * reconcile sweep never asks a PSP about money no PSP holds.
 */
// The race tests register `Order::retrieved` hooks; drop them so no later
// test in the process inherits one (only the `retrieved` event, never the
// model's own `creating` hooks).
afterEach(function (): void {
    Event::forget('eloquent.retrieved: '.Order::class);
});

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 12:00:00'));
});

it('answers the transfer\'s due day, end of day, and none at the entrance', function (): void {
    $this->withBrand();
    $window = app(PaymentWindow::class);

    $transfer = Order::factory()->create(['status' => OrderStatus::Pending, 'settlement_due_on' => '2026-10-05']);
    deferredPendingPayment($transfer);

    $door = deferredCartOrder(['registration']);
    deferredPendingPayment($door, SettlementAccount::PROVIDER_ON_SITE);
    // A cart order's window is normally its cart's `expires_at` — a deferred
    // one has none.
    Cart::factory()->create(['status' => CartStatus::CheckedOut, 'checked_out_order_id' => $door->id, 'expires_at' => now()->addMinutes(60)]);

    expect($window->endsFor($transfer)?->toIso8601String())->toBe(Carbon::parse('2026-10-05')->endOfDay()->toIso8601String())
        ->and($window->endsFor($door))->toBeNull()
        ->and($window->awaitsDeferredSettlement($transfer))->toBeTrue()
        ->and($window->awaitsDeferredSettlement(Order::factory()->create()))->toBeFalse();
});

it('ends the transfer\'s due day at midnight in the brand\'s own zone, not UTC', function (): void {
    $brand = $this->withBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));

    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'settlement_due_on' => '2026-10-05']);
    deferredPendingPayment($order);

    $endsAt = app(PaymentWindow::class)->endsFor($order);

    // 2026-10-05 23:59:59 CEST — shown as the 5th in Berlin, never the 6th.
    expect($endsAt?->copy()->utc()->toIso8601String())->toBe('2026-10-05T21:59:59+00:00')
        ->and($endsAt?->copy()->setTimezone('Europe/Berlin')->toDateString())->toBe('2026-10-05');
});

it('never sweeps a registration order that awaits a deferred settlement, and still sweeps the plain one', function (): void {
    $this->withBrand();
    // A brand that also offers a hosted checkout — the population the
    // registration sweep is about.
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();

    $awaiting = Order::factory()->create(['status' => OrderStatus::Pending, 'settles_type' => 'registration', 'settles_id' => (string) Str::ulid()]);
    $awaiting->forceFill(['created_at' => now()->subHours(2), 'settlement_due_on' => '2026-09-01'])->save();
    deferredPendingPayment($awaiting);

    $plain = Order::factory()->create(['status' => OrderStatus::Pending, 'settles_type' => 'registration', 'settles_id' => (string) Str::ulid()]);
    $plain->forceFill(['created_at' => now()->subHours(2)])->save();

    app(ExpireRegistrationOrders::class)->handle();

    expect($awaiting->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($plain->fresh()->status)->toBe(OrderStatus::Cancelled);
});

it('never sweeps a checked-out cart whose order awaits a deferred settlement', function (): void {
    $this->withBrand();

    $cart = Cart::factory()->create();
    CartLine::factory()->forCart($cart)->registration()->create();
    $order = Order::factory()->settles('cart', $cart->id)->create(['status' => OrderStatus::Pending]);
    $cart->forceFill(['status' => CartStatus::CheckedOut, 'checked_out_order_id' => $order->id, 'expires_at' => now()->subMinute()])->save();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_ON_SITE);

    expect(app(ExpireCarts::class)->handle())->toBe(0)
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut);
});

it('keeps an awaiting order after its row is disconnected', function (): void {
    $this->withBrand();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();

    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'settles_type' => 'registration', 'settles_id' => (string) Str::ulid()]);
    $order->forceFill(['created_at' => now()->subHours(2), 'settlement_due_on' => '2026-10-05'])->save();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $transfer);

    app(DisconnectSettlementAccount::class)->handle($transfer);
    app(ExpireRegistrationOrders::class)->handle();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and(app(PaymentWindow::class)->endsFor($order->fresh())?->toDateString())->toBe('2026-10-05');
});

it('expires a stray deferred row when another payment settles the order', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);
    $transfer = deferredPendingPayment($order);
    $card = Payment::factory()->create(['order_id' => $order->id, 'provider' => 'stripe', 'status' => PaymentStatus::Pending]);

    app(RecordPaymentSuccess::class)->handle($card);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($transfer->fresh()->status)->toBe(PaymentStatus::Expired)
        ->and($card->fresh()->status)->toBe(PaymentStatus::Succeeded);
});

it('never asks a provider about a deferred payment in the reconcile sweep', function (): void {
    // An `external_id` on the row, so only the provider decides: without it
    // the query's own `whereNotNull('external_id')` would keep the row out
    // and this could never fail. Any PSP call would be a stray request.
    $this->withBrand();
    $payments = [];
    Http::preventStrayRequests();
    Http::fake();

    foreach ([SettlementAccount::PROVIDER_BANK_TRANSFER, SettlementAccount::PROVIDER_ON_SITE] as $provider) {
        $order = Order::factory()->create(['status' => OrderStatus::Pending]);
        $payment = deferredPendingPayment($order, $provider);
        $payment->forceFill(['created_at' => now()->subHour(), 'external_id' => 'ext_'.$provider])->save();
        $payments[] = $payment;
    }

    $this->artisan('commerce:reconcile-payments', ['--pending' => true])->assertSuccessful();

    Http::assertNothingSent();

    foreach ($payments as $payment) {
        expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
    }
});

it('re-checks under the lock that the registration order was not moved to a transfer after the query', function (): void {
    $this->withBrand();

    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'settles_type' => 'registration', 'settles_id' => (string) Str::ulid()]);
    $order->forceFill(['created_at' => now()->subHours(2)])->save();

    // The payer picks a transfer after the sweep read the order and before
    // it locks it: the hydration is the moment between the two.
    $armed = true;
    Order::retrieved(function (Order $retrieved) use (&$armed, $order): void {
        if ($armed && $retrieved->id === $order->id) {
            $armed = false;
            deferredPendingPayment($retrieved);
        }
    });

    try {
        expect(app(ExpireRegistrationOrders::class)->handle())->toBe(0);
    } finally {
        $armed = false;
    }

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('re-checks under the lock that the cart order was not moved to a door payment after the query', function (): void {
    $this->withBrand();

    $cart = Cart::factory()->create();
    CartLine::factory()->forCart($cart)->registration()->create();
    $order = Order::factory()->settles('cart', $cart->id)->create(['status' => OrderStatus::Pending]);
    $cart->forceFill(['status' => CartStatus::CheckedOut, 'checked_out_order_id' => $order->id, 'expires_at' => now()->subMinute()])->save();

    $armed = true;
    Order::retrieved(function (Order $retrieved) use (&$armed, $order): void {
        if ($armed && $retrieved->id === $order->id) {
            $armed = false;
            deferredPendingPayment($retrieved, SettlementAccount::PROVIDER_ON_SITE);
        }
    });

    try {
        expect(app(ExpireCarts::class)->handle())->toBe(0);
    } finally {
        $armed = false;
    }

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut);
});

it('never sweeps an order that awaits a deferred settlement even with an older hosted row', function (): void {
    // `HostedPaymentProbe::ask()` reads the newest pending row of any
    // provider; with a newer deferred row it answers `Unanswerable`, which
    // lets a sweep proceed. The query exclusion keeps the order away from
    // the probe entirely.
    $this->withBrand();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();

    $direct = Order::factory()->create(['status' => OrderStatus::Pending, 'settles_type' => 'registration', 'settles_id' => (string) Str::ulid()]);
    $direct->forceFill(['created_at' => now()->subHours(2), 'settlement_due_on' => '2026-10-05'])->save();

    $cart = Cart::factory()->create();
    CartLine::factory()->forCart($cart)->registration()->create();
    $cartOrder = Order::factory()->settles('cart', $cart->id)->create(['status' => OrderStatus::Pending]);
    $cart->forceFill(['status' => CartStatus::CheckedOut, 'checked_out_order_id' => $cartOrder->id, 'expires_at' => now()->subMinute()])->save();

    $rows = [];

    foreach ([$direct, $cartOrder] as $order) {
        $hosted = Payment::factory()->create(['order_id' => $order->id, 'provider' => SettlementAccount::PROVIDER_MOLLIE, 'status' => PaymentStatus::Pending, 'external_id' => 'tr_'.$order->id]);
        $hosted->forceFill(['created_at' => now()->subHours(2)])->save();
        $rows[] = $hosted;
        $rows[] = deferredPendingPayment($order);
    }

    expect(app(ExpireRegistrationOrders::class)->handle())->toBe(0)
        ->and(app(ExpireCarts::class)->handle())->toBe(0)
        ->and($direct->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cartOrder->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut);

    foreach ($rows as $row) {
        expect($row->fresh()->status)->toBe(PaymentStatus::Pending);
    }
});
