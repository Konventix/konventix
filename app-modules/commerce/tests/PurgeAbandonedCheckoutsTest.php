<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\PurgeAbandonedCheckouts;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * D-CHK-06 (#649): an abandoned checkout is kept thirty days and then
 * deleted with everything Commerce wrote for it — but never one that holds
 * money, a document or a coupon use still in play.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-10 03:17:00'));
});

/**
 * An abandoned cart checkout as the sweep leaves it: the expired cart with
 * its registration line, the order with its line, a coupon use given back
 * with its discount row, and the attempt that ran out.
 *
 * @return array{order: Order, cart: Cart, line: OrderLine, redemption: CouponRedemption, payment: Payment}
 */
function abandonedPurgeCheckout(int $abandonedDaysAgo = AbandonedCheckouts::RETENTION_DAYS + 1): array
{
    $cart = Cart::factory()->create(['status' => CartStatus::Expired]);
    $cartLine = CartLine::factory()->forCart($cart)->registration()->create();

    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'settles_id' => $cart->id,
        'request_key' => $cart->id,
        'status' => OrderStatus::Abandoned,
        'abandoned_at' => now()->subDays($abandonedDaysAgo),
    ]);
    $cart->forceFill(['checked_out_order_id' => $order->id])->save();

    $line = OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'settles_kind' => 'registration',
        'settles_ref' => $cartLine->ref_id,
    ]);

    $redemption = CouponRedemption::factory()->forCode(CouponCode::factory()->create())->create([
        'order_id' => $order->id,
        'state' => CouponRedemptionState::Released,
        'released_reason' => AbandonedCheckouts::REASON,
        'released_at' => now()->subDays($abandonedDaysAgo),
    ]);
    OrderLineDiscount::factory()->create([
        'order_line_id' => $line->id,
        'coupon_redemption_id' => $redemption->id,
        'discount_net' => '5.00',
        'discount_gross' => '5.95',
    ]);

    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'status' => PaymentStatus::Expired,
        'failure_reason' => 'checkout_expired',
        'failed_at' => now()->subDays($abandonedDaysAgo),
    ]);

    return ['order' => $order, 'cart' => $cart, 'line' => $line, 'redemption' => $redemption, 'payment' => $payment];
}

function abandonedPurgeRun(): int
{
    return app(ActionDispatcher::class)
        ->as(Actor::system('commerce:purge-abandoned-checkouts'))
        ->dispatch(PurgeAbandonedCheckouts::class);
}

it('deletes an abandoned checkout past thirty days with its lines, discounts, coupon uses, attempts and cart', function (): void {
    $this->withBrand();
    $checkout = abandonedPurgeCheckout();

    expect(abandonedPurgeRun())->toBe(1)
        ->and(Order::withoutBrandScope()->whereKey($checkout['order']->id)->exists())->toBeFalse()
        ->and(OrderLine::withoutBrandScope()->where('order_id', $checkout['order']->id)->exists())->toBeFalse()
        ->and(OrderLineDiscount::withoutBrandScope()->where('order_line_id', $checkout['line']->id)->exists())->toBeFalse()
        ->and(CouponRedemption::withoutBrandScope()->whereKey($checkout['redemption']->id)->exists())->toBeFalse()
        ->and(Payment::withoutBrandScope()->where('order_id', $checkout['order']->id)->exists())->toBeFalse()
        ->and(Cart::withoutBrandScope()->whereKey($checkout['cart']->id)->exists())->toBeFalse()
        ->and(CartLine::withoutBrandScope()->where('cart_id', $checkout['cart']->id)->exists())->toBeFalse();

    $audit = DB::table('audit_log_entries')->where('action', PurgeAbandonedCheckouts::AUDIT_ACTION)->sole();

    expect($audit->subject_id)->toBe($checkout['order']->id)
        ->and($audit->actor_type)->toBe('system')
        ->and(json_decode((string) $audit->context, true))->toMatchArray(['settles_type' => 'cart', 'currency' => 'EUR']);
});

it('keeps an abandoned checkout for its first thirty days', function (): void {
    $this->withBrand();
    $checkout = abandonedPurgeCheckout(AbandonedCheckouts::RETENTION_DAYS - 1);

    expect(abandonedPurgeRun())->toBe(0)
        ->and(Order::withoutBrandScope()->whereKey($checkout['order']->id)->exists())->toBeTrue();
});

it('never deletes an abandoned checkout that holds money, a document or a coupon use in play', function (Closure $mark): void {
    $this->withBrand();
    $checkout = abandonedPurgeCheckout();
    $mark($checkout['order'], $checkout);

    expect(abandonedPurgeRun())->toBe(0)
        ->and(Order::withoutBrandScope()->whereKey($checkout['order']->id)->exists())->toBeTrue()
        ->and(Payment::withoutBrandScope()->where('order_id', $checkout['order']->id)->exists())->toBeTrue()
        ->and(Cart::withoutBrandScope()->whereKey($checkout['cart']->id)->exists())->toBeTrue();
})->with([
    'unapplied money that arrived late' => [fn (Order $order) => Payment::factory()->succeeded()->create(['order_id' => $order->id])],
    'money that was refunded again' => [fn (Order $order) => Payment::factory()->create(['order_id' => $order->id, 'status' => PaymentStatus::Reversed, 'received_at' => now()])],
    'a reversal row' => [fn (Order $order) => PaymentReversal::factory()->create(['order_id' => $order->id])],
    'an invoice' => [fn (Order $order) => Invoice::factory()->forOrder($order)->create()],
    'a credit note' => [fn (Order $order) => CreditNote::factory()->create(['order_id' => $order->id])],
    'a coupon use that was not given back' => [fn (Order $order, array $checkout) => $checkout['redemption']->forceFill(['state' => CouponRedemptionState::Reserved])->save()],
]);

it('never deletes an order that is not an abandoned checkout, however old', function (OrderStatus $status): void {
    $this->withBrand();
    $checkout = abandonedPurgeCheckout();
    $checkout['order']->forceFill(['status' => $status])->save();

    expect(abandonedPurgeRun())->toBe(0)
        ->and(Order::withoutBrandScope()->whereKey($checkout['order']->id)->exists())->toBeTrue();
})->with([OrderStatus::Cancelled, OrderStatus::Pending, OrderStatus::Paid]);

it('runs as commerce:purge-abandoned-checkouts, daily at night', function (): void {
    $this->withBrand();
    abandonedPurgeCheckout();

    $this->artisan('commerce:purge-abandoned-checkouts')
        ->expectsOutputToContain('Purged 1 abandoned checkout(s) older than 30 days.')
        ->assertSuccessful();

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'commerce:purge-abandoned-checkouts'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('17 3 * * *');
});
