<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\ExpireRegistrationOrders;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\HostedPaymentState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;

/**
 * D-CHK-01 (ADR-0094, #649): the checkout-grace sweep ends a checkout nobody
 * paid for as `abandoned`, and only a real failure — or a release valve that
 * fired — as `cancelled`. Both still report `OrderCancelled` and
 * `OrderLineCancelled`, so the coupon use, the stock and the registration
 * line are released exactly as before; only the reason says which it was.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-02 12:00:00'));
});

/**
 * The PSP answers whatever `$state` says (#231); "nothing was paid" unless a
 * test says otherwise.
 */
final class AbandonedCheckoutSweepTestAdapter implements ProvidesHostedCheckout, SettlementAdapter
{
    public static HostedPaymentState $state = HostedPaymentState::NotPaid;

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        return null;
    }

    public function startCheckout(SettlementAccount $account, Order $order, string $returnUrl): CheckoutRedirect
    {
        return new CheckoutRedirect(paymentId: 'unused', url: 'https://checkout.test/unused');
    }

    public function hostedPaymentState(Payment $payment): HostedPaymentState
    {
        return self::$state;
    }

    public function defaultCheckoutLabel(): string
    {
        return 'Test checkout';
    }
}

/**
 * A checked-out cart past its grace whose order is pending, with one
 * registration line on both, and the given payment rows. Returns the order.
 *
 * @param  list<array<string, mixed>>  $payments  attributes per payment row
 */
function abandonedSweepCartOrder(array $payments): Order
{
    AbandonedCheckoutSweepTestAdapter::$state = HostedPaymentState::NotPaid;

    foreach ([SettlementAccount::PROVIDER_STRIPE, SettlementAccount::PROVIDER_MOLLIE, SettlementAccount::PROVIDER_UNZER] as $provider) {
        app(SettlementAdapterRegistry::class)->register($provider, AbandonedCheckoutSweepTestAdapter::class);
    }

    $cart = Cart::factory()->create();
    $line = CartLine::factory()->forCart($cart)->registration()->create();

    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'settles_id' => $cart->id,
        'request_key' => $cart->id,
        'status' => OrderStatus::Pending,
        'total_gross' => '59.50',
        'currency' => 'EUR',
    ]);
    OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'settles_kind' => 'registration',
        'settles_ref' => $line->ref_id,
    ]);

    foreach ($payments as $attributes) {
        Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => SettlementAccount::PROVIDER_STRIPE,
            'amount' => '59.50',
            'currency' => 'EUR',
            ...$attributes,
        ]);
    }

    $cart->forceFill([
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => $order->id,
        'expires_at' => now()->subMinute(),
    ])->save();

    return $order;
}

it('ends a checkout nobody paid for as abandoned and reports it with checkout_abandoned', function (): void {
    $this->withBrand();
    $order = abandonedSweepCartOrder([['status' => PaymentStatus::Pending]]);
    $cart = Cart::withoutBrandScope()->where('checked_out_order_id', $order->id)->sole();

    Event::fake([OrderCancelled::class, OrderLineCancelled::class, CartLineExpired::class]);

    expect(app(ExpireCarts::class)->handle())->toBe(1);

    $order->refresh();

    expect($order->status)->toBe(OrderStatus::Abandoned)
        ->and($order->abandoned_at?->equalTo(now()))->toBeTrue()
        ->and($cart->refresh()->status)->toBe(CartStatus::Expired);

    // The same shape every canceller reports, under the new reason — the
    // coupon use, the stock and Registration's line hang on it unchanged.
    Event::assertDispatchedTimes(OrderCancelled::class, 1);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $e): bool => $e->orderId === $order->id
        && $e->reasonCode === AbandonedCheckouts::REASON
        && $e->settlesType === 'cart'
        && $e->cancelledByUserId === null);
    Event::assertDispatched(OrderLineCancelled::class, fn (OrderLineCancelled $e): bool => $e->orderId === $order->id
        && $e->kind === 'registration'
        && $e->reasonCode === AbandonedCheckouts::REASON);
    Event::assertDispatched(CartLineExpired::class, fn (CartLineExpired $e): bool => $e->cartId === $cart->id);
});

it('ends an order as abandoned when every attempt ended for an abandon reason', function (array $payments): void {
    $this->withBrand();
    $order = abandonedSweepCartOrder($payments);

    app(ExpireCarts::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Abandoned);
})->with([
    'no attempt at all' => [[]],
    'a Stripe session that expired' => [[['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired', 'failed_at' => now()]]],
    'four Stripe sessions in nine minutes (F92AZ4B3)' => [[
        ['status' => PaymentStatus::Superseded, 'failure_reason' => 'superseded', 'failed_at' => now()],
        ['status' => PaymentStatus::Superseded, 'failure_reason' => 'superseded', 'failed_at' => now()],
        ['status' => PaymentStatus::Superseded, 'failure_reason' => 'superseded', 'failed_at' => now()],
        ['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired', 'failed_at' => now()],
    ]],
    'a Mollie payment that expired' => [[['provider' => 'mollie', 'status' => PaymentStatus::Expired, 'failure_reason' => 'expired', 'failed_at' => now()]]],
    'a Mollie payment cancelled, recorded failed before 0.37.0' => [[['provider' => 'mollie', 'status' => PaymentStatus::Failed, 'failure_reason' => 'canceled', 'failed_at' => now()]]],
    'an Unzer Paypage cancelled' => [[['provider' => 'unzer', 'status' => PaymentStatus::Expired, 'failure_reason' => 'canceled', 'failed_at' => now()]]],
]);

it('keeps an order with a real failure an ordinary cancellation', function (array $payments): void {
    $this->withBrand();
    $order = abandonedSweepCartOrder($payments);

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);

    app(ExpireCarts::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($order->abandoned_at)->toBeNull();

    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $e): bool => $e->orderId === $order->id
        && $e->reasonCode === ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED);
    Event::assertDispatched(OrderLineCancelled::class, fn (OrderLineCancelled $e): bool => $e->reasonCode === ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED);
})->with([
    'a Stripe async failure' => [[['status' => PaymentStatus::Failed, 'failure_reason' => 'async_payment_failed', 'failed_at' => now()]]],
    'a Mollie failure' => [[['provider' => 'mollie', 'status' => PaymentStatus::Failed, 'failure_reason' => 'failed', 'failed_at' => now()]]],
    'an abandoned attempt, then a real failure' => [[
        ['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired', 'failed_at' => now()],
        ['status' => PaymentStatus::Failed, 'failure_reason' => 'async_payment_failed', 'failed_at' => now()],
    ]],
    'an expiry nobody gave a reason for' => [[['status' => PaymentStatus::Expired, 'failure_reason' => null, 'failed_at' => now()]]],
]);

it('keeps an order whose release valve fired an ordinary cancellation', function (): void {
    // #231: the provider could not be asked for a day. Nobody knows what
    // happened to the money, an operator is told — that is no abandoned
    // checkout.
    config(['commerce.sweeps.unknown_payment_grace_hours' => 24]);
    $this->withBrand();
    // ADR-0080 point 3: the payer's window, which the valve counts from,
    // exists where the brand offers a hosted checkout.
    cartCheckoutAccount();
    $order = abandonedSweepCartOrder([['status' => PaymentStatus::Pending]]);
    Cart::withoutBrandScope()->where('checked_out_order_id', $order->id)->update(['expires_at' => now()->subDays(2)]);
    AbandonedCheckoutSweepTestAdapter::$state = HostedPaymentState::Unreachable;

    app(ExpireCarts::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
});

it('leaves a direct registration order to its own sweep as cancelled (it keeps its reason for Registration)', function (): void {
    $this->withBrand();
    app(SettlementAdapterRegistry::class)->register(SettlementAccount::PROVIDER_STRIPE, AbandonedCheckoutSweepTestAdapter::class);
    AbandonedCheckoutSweepTestAdapter::$state = HostedPaymentState::NotPaid;

    $order = Order::factory()->create([
        'settles_type' => 'registration',
        'status' => OrderStatus::Pending,
        'total_gross' => '59.50',
        'currency' => 'EUR',
    ]);
    $order->forceFill(['created_at' => now()->subMinutes(PaymentWindow::MINUTES + 120)])->save();

    Event::fake([OrderCancelled::class]);

    app(ExpireRegistrationOrders::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $e): bool => $e->reasonCode === ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED);
});

it('records money that arrives for an abandoned checkout as unapplied, and the order stays abandoned', function (): void {
    $this->withBrand();
    $order = abandonedSweepCartOrder([['status' => PaymentStatus::Pending, 'external_id' => 'cs_late_1']]);
    app(ExpireCarts::class)->handle();

    Event::fake([PaymentUnapplied::class]);

    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->sole();
    app(RecordPaymentSuccess::class)->handle($payment);

    expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($order->refresh()->status)->toBe(OrderStatus::Abandoned)
        ->and(Payment::withoutBrandScope()->unapplied()->pluck('id')->all())->toBe([$payment->id]);

    Event::assertDispatched(PaymentUnapplied::class, fn (PaymentUnapplied $e): bool => $e->orderId === $order->id && $e->amount === '59.50');
});

it('reads the abandoned shape off the order\'s own rows', function (): void {
    $this->withBrand();
    $abandoned = abandonedSweepCartOrder([['status' => PaymentStatus::Expired, 'failure_reason' => 'checkout_expired', 'failed_at' => now()]]);
    $failed = abandonedSweepCartOrder([['status' => PaymentStatus::Failed, 'failure_reason' => 'async_payment_failed', 'failed_at' => now()]]);
    $booked = abandonedSweepCartOrder([['provider' => SettlementAccount::PROVIDER_BANK_TRANSFER, 'status' => PaymentStatus::Expired, 'failure_reason' => 'superseded', 'failed_at' => now()]]);
    $settled = abandonedSweepCartOrder([['status' => PaymentStatus::Succeeded, 'received_at' => now()]]);

    expect(AbandonedCheckouts::qualifies($abandoned))->toBeTrue()
        ->and(AbandonedCheckouts::qualifies($failed))->toBeFalse()
        // A person's route (ADR-0081) is never an abandoned checkout, in
        // any state.
        ->and(AbandonedCheckouts::qualifies($booked))->toBeFalse()
        ->and(AbandonedCheckouts::qualifies($settled))->toBeFalse();
});
