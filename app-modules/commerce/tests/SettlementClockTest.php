<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\ExpireRegistrationOrders;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\HostedPaymentState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\ProvidesHostedCheckout;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0081 (#438): whether a sweep may cancel an order is read from the
 * order alone — its open person-settled payment, its invoice — never from
 * what the brand offers today. One test per row of the spec's table plus
 * the two #438 criteria.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-08 12:00:00'));
});

/**
 * The PSP answers "not paid" to every question, i.e. the order may be
 * cancelled (#231).
 */
final class SettlementClockTestAdapter implements ProvidesHostedCheckout, SettlementAdapter
{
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
        return HostedPaymentState::NotPaid;
    }

    public function defaultCheckoutLabel(): string
    {
        return 'Test checkout';
    }
}

/**
 * A checked-out cart past its grace whose order is pending, with the given
 * payment row (a hosted Stripe session by default). Returns the order.
 */
function clockTestCartOrder(?string $provider = SettlementAccount::PROVIDER_STRIPE): Order
{
    app(SettlementAdapterRegistry::class)->register(SettlementAccount::PROVIDER_STRIPE, SettlementClockTestAdapter::class);

    $cart = Cart::factory()->create();

    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'settles_id' => $cart->id,
        'request_key' => $cart->id,
        'status' => OrderStatus::Pending,
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    if ($provider === SettlementAccount::PROVIDER_STRIPE) {
        Payment::factory()->create([
            'order_id' => $order->id,
            'provider' => $provider,
            'external_id' => 'cs_clock_1',
            'amount' => '119.00',
            'currency' => 'EUR',
        ]);
    } elseif ($provider !== null) {
        deferredPendingPayment($order, $provider);
    }

    $cart->forceFill([
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => $order->id,
        'expires_at' => now()->subMinute(),
    ])->save();

    return $order;
}

/**
 * A direct registration order past the window, with an optional payment row.
 */
function clockTestRegistrationOrder(?string $provider = null): Order
{
    app(SettlementAdapterRegistry::class)->register(SettlementAccount::PROVIDER_STRIPE, SettlementClockTestAdapter::class);

    $order = Order::factory()->create([
        'settles_type' => 'registration',
        'status' => OrderStatus::Pending,
        'total_gross' => '59.50',
        'currency' => 'EUR',
    ]);
    $order->forceFill(['created_at' => now()->subMinutes(PaymentWindow::MINUTES + 120)])->save();

    if ($provider !== null) {
        deferredPendingPayment($order, $provider);
    }

    return $order;
}

function clockTestRunBothSweeps(): void
{
    app(ExpireCarts::class)->handle();
    app(ExpireRegistrationOrders::class)->handle();
}

it('sweeps a hosted cart order once its grace has run out', function (): void {
    $this->withBrand();
    cartCheckoutAccount();

    $order = clockTestCartOrder();

    // D-CHK-01: nobody paid and nothing failed — an abandoned checkout.
    expect(app(ExpireCarts::class)->handle())->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatus::Abandoned);
});

it('sweeps a hosted registration order once its window has run out', function (): void {
    $this->withBrand();
    cartCheckoutAccount();

    $order = clockTestRegistrationOrder();
    Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'external_id' => 'cs_clock_reg',
        'amount' => '59.50',
        'currency' => 'EUR',
    ]);

    expect(app(ExpireRegistrationOrders::class)->handle())->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatus::Cancelled);
});

it('never sweeps an order waiting on a bank transfer, an on-site payment or a booking', function (string $provider): void {
    $this->withBrand();
    cartCheckoutAccount();

    $cartOrder = clockTestCartOrder($provider);
    $registrationOrder = clockTestRegistrationOrder($provider);

    clockTestRunBothSweeps();

    expect($cartOrder->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($registrationOrder->refresh()->status)->toBe(OrderStatus::Pending);
})->with([
    'bank transfer' => SettlementAccount::PROVIDER_BANK_TRANSFER,
    'on site' => SettlementAccount::PROVIDER_ON_SITE,
    'manual booking' => SettlementAccount::PROVIDER_MANUAL,
]);

it('never sweeps an invoiced registration order', function (): void {
    $this->withBrand();
    cartCheckoutAccount();

    $order = clockTestRegistrationOrder();
    Invoice::factory()->forOrder($order)->create();

    clockTestRunBothSweeps();

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('keeps a backfilled legacy manual order off the clock after the brand connects a hosted account', function (): void {
    $this->withBrand();

    // A pending direct registration order, no payment, no invoice, and a
    // brand without accounts: the shape the old brand predicate protected.
    $order = clockTestRegistrationOrder();

    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_08_200000_record_the_settlement_route_of_orders_waiting_for_a_person.php');
    $migration->up();
    $migration->up(); // idempotent

    $rows = Payment::withoutBrandScope()->where('order_id', $order->id)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->provider)->toBe(SettlementAccount::PROVIDER_MANUAL)
        ->and($rows->first()->status)->toBe(PaymentStatus::Pending)
        ->and($rows->first()->brand_id)->toBe($order->brand_id);

    // The brand now offers Stripe; time passes well beyond the window.
    cartCheckoutAccount();
    $this->travel(PaymentWindow::MINUTES + 120)->minutes();

    app(ExpireRegistrationOrders::class)->handle();

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('backfills every eligible order, however many pages that takes, and an order whose only rows failed', function (): void {
    $this->withBrand();

    $orders = collect(range(1, 5))->map(fn (): Order => clockTestRegistrationOrder());
    $failedOnly = clockTestRegistrationOrder();
    Payment::factory()->create([
        'order_id' => $failedOnly->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'status' => PaymentStatus::Failed,
        'external_id' => 'cs_clock_failed_only',
        'amount' => '59.50',
        'currency' => 'EUR',
    ]);

    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_08_200000_record_the_settlement_route_of_orders_waiting_for_a_person.php');
    $migration->chunk = 2;
    $migration->up();

    foreach ($orders as $order) {
        expect(Payment::withoutBrandScope()->where('order_id', $order->id)->where('provider', SettlementAccount::PROVIDER_MANUAL)->where('status', PaymentStatus::Pending)->count())->toBe(1);
    }

    expect(Payment::withoutBrandScope()->where('order_id', $failedOnly->id)->where('provider', SettlementAccount::PROVIDER_MANUAL)->where('status', PaymentStatus::Pending)->count())->toBe(1);
});

it('books a backfilled manual row through the one success path and expires an older transfer row', function (): void {
    $this->withBrand();

    $order = clockTestRegistrationOrder(SettlementAccount::PROVIDER_BANK_TRANSFER);
    $transfer = Payment::withoutBrandScope()->where('order_id', $order->id)->firstOrFail();
    $transfer->forceFill(['created_at' => now()->subHour()])->save();
    $manual = deferredPendingPayment($order, SettlementAccount::PROVIDER_MANUAL);

    commerceBookPayment($order);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($manual->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($transfer->refresh()->status)->toBe(PaymentStatus::Expired);
});

it('books a backfilled manual row on its own', function (): void {
    $this->withBrand();

    $order = clockTestRegistrationOrder();
    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_08_200000_record_the_settlement_route_of_orders_waiting_for_a_person.php');
    $migration->up();

    commerceBookPayment($order);

    $row = Payment::withoutBrandScope()->where('order_id', $order->id)->firstOrFail();

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($row->provider)->toBe(SettlementAccount::PROVIDER_MANUAL)
        ->and($row->status)->toBe(PaymentStatus::Succeeded);
});

it('expires a pending manual row when the order is paid online', function (): void {
    $this->withBrand();
    cartCheckoutAccount();

    $order = clockTestRegistrationOrder();
    $manual = deferredPendingPayment($order, SettlementAccount::PROVIDER_MANUAL);
    $hosted = Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'external_id' => 'cs_clock_online',
        'amount' => '59.50',
        'currency' => 'EUR',
    ]);

    app(RecordPaymentSuccess::class)->handle($hosted);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($manual->refresh()->status)->toBe(PaymentStatus::Expired);
});

it('leaves an order that already has an open payment row alone when backfilling', function (): void {
    $this->withBrand();

    $order = clockTestRegistrationOrder();
    Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'status' => PaymentStatus::Pending,
        'external_id' => 'cs_clock_failed',
        'amount' => '59.50',
        'currency' => 'EUR',
    ]);

    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_08_200000_record_the_settlement_route_of_orders_waiting_for_a_person.php');
    $migration->up();

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(1);
});

it('writes no manual row for an order outside the exact population', function (string $shape): void {
    $this->withBrand();

    $order = clockTestRegistrationOrder();

    match ($shape) {
        'hosted brand' => cartCheckoutAccount(),
        'invoiced' => Invoice::factory()->forOrder($order)->create(),
        'paid' => $order->forceFill(['status' => OrderStatus::Paid])->save(),
        'cancelled' => $order->forceFill(['status' => OrderStatus::Cancelled])->save(),
        'reversed' => $order->forceFill(['status' => OrderStatus::PaymentReversed])->save(),
        'cart order' => $order->forceFill(['settles_type' => 'cart'])->save(),
    };

    $migration = require base_path('app-modules/commerce/database/migrations/2026_10_08_200000_record_the_settlement_route_of_orders_waiting_for_a_person.php');
    $migration->up();

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->where('provider', SettlementAccount::PROVIDER_MANUAL)->count())->toBe(0);
})->with(['hosted brand', 'invoiced', 'paid', 'cancelled', 'reversed', 'cart order']);

it('still sweeps a hosted cart order after the brand disconnects its hosted account', function (): void {
    $this->withBrand();
    $account = cartCheckoutAccount();

    $order = clockTestCartOrder();

    $account->forceFill(['disconnected_at' => now()])->save();

    expect(app(ExpireCarts::class)->handle())->toBe(1)
        ->and($order->refresh()->status)->toBe(OrderStatus::Abandoned);
});

it('answers the policy of each route', function (): void {
    $this->withBrand();
    cartCheckoutAccount();
    $window = app(PaymentWindow::class);

    // hosted: a cart order ends with its cart's hold, and that is enforced.
    $cartOrder = clockTestCartOrder();
    $cart = Cart::withoutBrandScope()->where('checked_out_order_id', $cartOrder->id)->firstOrFail();
    $hosted = $window->policyFor($cartOrder);

    expect($hosted->route)->toBe('hosted')
        ->and($hosted->enforced)->toBeTrue()
        ->and($hosted->endsAt->equalTo($cart->expires_at))->toBeTrue();

    // hosted, direct registration: the window from placement.
    $direct = clockTestRegistrationOrder();
    $directPolicy = $window->policyFor($direct);

    expect($directPolicy->route)->toBe('hosted')
        ->and($directPolicy->enforced)->toBeTrue()
        ->and($directPolicy->endsAt->equalTo($direct->created_at->copy()->addMinutes(PaymentWindow::MINUTES)))->toBeTrue();

    // bank transfer: the end of the due day in the brand's zone, not enforced.
    $transfer = clockTestRegistrationOrder(SettlementAccount::PROVIDER_BANK_TRANSFER);
    $transfer->forceFill(['settlement_due_on' => '2026-10-12'])->save();
    $transferPolicy = $window->policyFor($transfer->refresh());
    $expectedEnd = Carbon::parse('2026-10-12', app(ResolveBrandTimezone::class)->handle($transfer->brand_id))->endOfDay()->utc();

    expect($transferPolicy->route)->toBe('bank_transfer')
        ->and($transferPolicy->enforced)->toBeFalse()
        ->and($transferPolicy->endsAt->equalTo($expectedEnd))->toBeTrue();

    // on site and manual: no deadline, not enforced.
    foreach (['on_site' => SettlementAccount::PROVIDER_ON_SITE, 'manual' => SettlementAccount::PROVIDER_MANUAL] as $route => $provider) {
        $policy = $window->policyFor(clockTestRegistrationOrder($provider));

        expect($policy->route)->toBe($route)
            ->and($policy->endsAt)->toBeNull()
            ->and($policy->enforced)->toBeFalse();
    }

    // invoice: no deadline, not enforced.
    $invoiced = clockTestRegistrationOrder();
    Invoice::factory()->forOrder($invoiced)->create();
    $invoicePolicy = $window->policyFor($invoiced);

    expect($invoicePolicy->route)->toBe('invoice')
        ->and($invoicePolicy->endsAt)->toBeNull()
        ->and($invoicePolicy->enforced)->toBeFalse();
});

it('reports a cart order it cancels the way every other canceller does', function (): void {
    $this->withBrand();
    cartCheckoutAccount();

    $order = clockTestCartOrder();
    // A real failure keeps the order an ordinary cancellation (D-CHK-01);
    // the abandoned shape has a test of its own (AbandonedCheckoutSweepTest).
    Payment::withoutBrandScope()->where('order_id', $order->id)->update([
        'status' => PaymentStatus::Failed->value,
        'failure_reason' => 'async_payment_failed',
        'failed_at' => now(),
    ]);
    OrderLine::factory()->forOrder($order)->create(['position' => 1, 'settles_kind' => 'registration', 'settles_ref' => (string) Str::ulid()]);
    OrderLine::factory()->forOrder($order)->create(['position' => 2, 'settles_kind' => 'product', 'settles_ref' => (string) Str::ulid()]);
    OrderLine::factory()->forOrder($order)->create(['position' => 3]);

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);

    app(ExpireCarts::class)->handle();

    Event::assertDispatchedTimes(OrderCancelled::class, 1);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $e): bool => $e->orderId === $order->id
        && $e->reasonCode === 'payment_window_expired'
        && $e->settlesType === 'cart'
        && $e->settlesId === $order->settles_id
        && $e->cancelledByUserId === null
        && $e->creditNoteId === null);
    Event::assertDispatchedTimes(OrderLineCancelled::class, 2);
    Event::assertDispatched(OrderLineCancelled::class, fn (OrderLineCancelled $e): bool => $e->kind === 'registration'
        && $e->reasonCode === 'payment_window_expired'
        && $e->orderRequestKey === $order->request_key);
});

it('leaves Registration to CartLineExpired when a cart order is swept', function (): void {
    $brand = $this->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();
    cartCheckoutAccount();

    $quota = Quota::factory()->withCapacity(5)->create();
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '30.00')
        ->create();
    $type->quotas()->attach($quota);

    $registration = app(SubmitRegistration::class)->handle(
        $type,
        (string) Str::ulid(),
        new SubmitRegistrationData(organizationName: null, billingRecipientName: 'Ada Lovelace', billingEmail: 'ada@example.test'),
    );

    // The submission placed the line in the cart; check that cart out.
    $cart = Cart::query()->findOrFail(CartLine::query()->where('ref_id', $registration->id)->sole()->cart_id);
    $order = clockTestCartOrder();
    $other = Cart::withoutBrandScope()->where('checked_out_order_id', $order->id)->firstOrFail();
    $other->forceFill(['status' => CartStatus::Expired, 'checked_out_order_id' => null])->save();
    $order->forceFill(['settles_id' => $cart->id, 'request_key' => $cart->id])->save();
    $cart->forceFill([
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => $order->id,
        'expires_at' => now()->subMinute(),
    ])->save();
    OrderLine::factory()->forOrder($order)->create(['position' => 1, 'settles_kind' => 'registration', 'settles_ref' => $registration->id]);

    Event::fake([RegistrationCancelled::class]);

    app(ExpireCarts::class)->handle();

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($quota->fresh()->consumed)->toBe(0);

    Event::assertDispatchedTimes(RegistrationCancelled::class, 1);
});
