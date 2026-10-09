<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\BookManualPayment;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus as RegistrationPaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Final review C1 (#357): the console's "Book payment" on an order that
 * waits on a transfer or a payment at the entrance settles that pending
 * row through `RecordPaymentSuccess` — the one path that emits
 * `OrderLineSettled` per cart line and expires stray deferred rows. An
 * order with no deferred row still books through the manual adapter.
 *
 * Helper names prefixed `deferredBooking*` (.ai/rules/tests.md).
 */
function deferredBookingRegistration(): Registration
{
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced()
        ->withGrants([new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)])
        ->create();

    return Registration::factory()->forType($type)->create([
        'status' => RegistrationStatus::Submitted,
        'payment_status' => RegistrationPaymentStatus::Pending,
    ]);
}

function deferredBookingPost(object $test, mixed $admin, Order $order): void
{
    $test->actingAs($admin)
        ->post("http://admin.commerce.test/admin/orders/{$order->id}/payment")
        ->assertRedirect()
        ->assertSessionHasNoErrors();
}

it('books an on-site cart order from the console and confirms its registration line', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $registration = deferredBookingRegistration();
    $order = deferredCartOrder(['registration', 'product']);
    OrderLine::query()->where('order_id', $order->id)->where('settles_kind', 'registration')
        ->update(['settles_ref' => $registration->id]);
    $deferred = deferredPendingPayment($order, SettlementAccount::PROVIDER_ON_SITE);

    $settled = [];
    $paid = [];
    Event::listen(OrderLineSettled::class, function (OrderLineSettled $e) use (&$settled): void {
        $settled[] = $e;
    });
    Event::listen(OrderPaid::class, function (OrderPaid $e) use (&$paid): void {
        $paid[] = $e;
    });

    deferredBookingPost($this, $admin, $order);

    $registration->refresh();
    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($deferred->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(1)
        ->and($registration->payment_status)->toBe(RegistrationPaymentStatus::Paid)
        ->and($registration->status)->toBe(RegistrationStatus::Confirmed)
        ->and($settled)->toHaveCount(2)
        ->and(collect($settled)->pluck('kind')->all())->toBe(['registration', 'product'])
        ->and($paid)->toHaveCount(1)
        ->and($paid[0]->settlementMethod)->toBe('on_site');
});

it('books a bank-transfer direct order and leaves no pending deferred row behind', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00']);
    $deferred = deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);

    Event::fake([OrderPaid::class, PaymentReceived::class]);

    deferredBookingPost($this, $admin, $order);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->fresh()->pendingDeferredPayment())->toBeNull()
        ->and($deferred->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(1);
    Event::assertDispatchedTimes(OrderPaid::class, 1);
    Event::assertDispatched(OrderPaid::class, fn (OrderPaid $e): bool => $e->orderId === $order->id
        && $e->settlementMethod === 'bank_transfer'
        && $e->amountPaid === '119.00'
        && $e->settlementAccountId === $account->id);
    Event::assertDispatched(PaymentReceived::class, fn (PaymentReceived $e): bool => $e->paymentId === $deferred->id
        && $e->settlementMethod === 'bank_transfer');
});

it('books an order without a deferred row through the manual adapter, as before', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = deferredCartOrder(['registration']);
    $expired = deferredPendingPayment($order, SettlementAccount::PROVIDER_ON_SITE);
    $expired->forceFill(['status' => PaymentStatus::Expired])->save();

    Event::fake([OrderPaid::class, PaymentReceived::class, OrderLineSettled::class]);

    deferredBookingPost($this, $admin, $order);

    $manual = Payment::withoutBrandScope()->where('order_id', $order->id)->where('provider', SettlementAccount::PROVIDER_MANUAL)->sole();
    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($manual->status)->toBe(PaymentStatus::Succeeded)
        ->and($manual->settlement_account_id)->toBeNull()
        ->and($manual->amount)->toBe('59.50')
        ->and($expired->fresh()->status)->toBe(PaymentStatus::Expired);
    Event::assertDispatched(OrderPaid::class, fn (OrderPaid $e): bool => $e->settlementMethod === 'manual'
        && $e->settlementAccountId === null
        && $e->amountPaid === '59.50');
    Event::assertDispatched(PaymentReceived::class, fn (PaymentReceived $e): bool => $e->settlementMethod === 'manual');
    // A cart order's lines settle on the manual path too, or its registrations never confirm.
    Event::assertDispatchedTimes(OrderLineSettled::class, 1);
});

it('refuses an adapter booking of another amount than the pending row awaits', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00', 'currency' => 'EUR']);
    $deferred = deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $adapter = app(SettlementAdapterRegistry::class)->forProvider(SettlementAccount::PROVIDER_BANK_TRANSFER);

    expect(fn () => $adapter->markOrderPaid($account->id, $order, '100.00', 'EUR', 'bank_transfer'))
        ->toThrow(RuntimeException::class);
    expect(fn () => $adapter->markOrderPaid($account->id, $order, '119.00', 'USD', 'bank_transfer'))
        ->toThrow(RuntimeException::class);

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($deferred->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('settles a deferred booking made while a console user is the running actor', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00', 'currency' => 'EUR']);
    $deferred = deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $adapter = app(SettlementAdapterRegistry::class)->forProvider(SettlementAccount::PROVIDER_BANK_TRANSFER);

    $booked = app(ActorContext::class)->runAs(
        Actor::fromPrincipal($admin),
        fn (): Order => $adapter->markOrderPaid($account->id, $order, '119.00', 'EUR', 'bank_transfer'),
    );

    expect($booked->status)->toBe(OrderStatus::Paid)
        ->and($deferred->fresh()->status)->toBe(PaymentStatus::Succeeded);
});

it('confirms the registration of a bank-transfer cart order the console books', function (): void {
    $this->withBrand();
    $registration = deferredBookingRegistration();
    $order = deferredCartOrder(['registration']);
    OrderLine::query()->where('order_id', $order->id)->update(['settles_ref' => $registration->id]);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);

    app(BookManualPayment::class)->handle($order);

    $registration->refresh();
    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($registration->payment_status)->toBe(RegistrationPaymentStatus::Paid)
        ->and($registration->status)->toBe(RegistrationStatus::Confirmed);
});

it('emits one OrderLineSettled per cart line when the console books a bank-transfer cart order', function (): void {
    $this->withBrand();
    $registration = deferredBookingRegistration();
    $order = deferredCartOrder(['registration']);
    OrderLine::query()->where('order_id', $order->id)->update(['settles_ref' => $registration->id]);
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, SettlementAccount::factory()->bankTransfer()->create());
    Event::fake([OrderLineSettled::class]);

    app(BookManualPayment::class)->handle($order);

    Event::assertDispatchedTimes(OrderLineSettled::class, 1);
    Event::assertDispatched(OrderLineSettled::class, fn (OrderLineSettled $event): bool => $event->orderId === $order->id
        && $event->kind === 'registration'
        && $event->refId === $registration->id);
});
