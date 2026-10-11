<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * #359: `BookPayment` books money received outside the platform with its
 * method, amount, day, reference, note and booker, and settles through
 * `RecordPaymentSuccess` (ADR-0071). Money for a cancelled order is recorded
 * as `PaymentUnapplied` and the order stays cancelled (ADR-0057 point 9).
 */
function bookPaymentUrl(Order $order): string
{
    return "http://admin.commerce.test/admin/orders/{$order->id}/payment";
}

it('books the pending bank-transfer row of a cart order with method, reference, note and booker', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = deferredCartOrder(['registration']);
    $pending = deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER);

    Event::fake([OrderPaid::class, PaymentReceived::class, OrderLineSettled::class]);

    $this->actingAs($admin)
        ->post(bookPaymentUrl($order), commerceBookingPayload($order, [
            'reference' => 'RE-2026-0042',
            'note' => 'Von Frau Muster, Sammelüberweisung',
        ]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $payment = $pending->fresh();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(1)
        ->and($payment->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->method)->toBe(PaymentMethod::BankTransfer)
        ->and($payment->reference)->toBe('RE-2026-0042')
        ->and($payment->note)->toBe('Von Frau Muster, Sammelüberweisung')
        ->and($payment->booked_by_user_id)->toBe($admin->id)
        ->and($payment->received_at)->not->toBeNull();

    Event::assertDispatched(PaymentReceived::class, fn (PaymentReceived $e): bool => $e->paymentId === $pending->id
        && $e->settlementMethod === 'bank_transfer'
        && $e->paymentMethod === 'bank_transfer');
    // The registration confirms through its line, not through the order.
    Event::assertDispatchedTimes(OrderLineSettled::class, 1);
    Event::assertDispatchedTimes(OrderPaid::class, 1);
});

it('books an order without a deferred row on a new manual row carrying the method', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '40.00']);

    Event::fake([PaymentReceived::class]);

    commerceBookPayment($order, PaymentMethod::Cash);

    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->provider)->toBe(SettlementAccount::PROVIDER_MANUAL)
        ->and($payment->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->method)->toBe(PaymentMethod::Cash)
        ->and($payment->settlement_account_id)->toBeNull();
    Event::assertDispatched(PaymentReceived::class, fn (PaymentReceived $e): bool => $e->paymentMethod === 'cash');
});

it('stores the day the money arrived, in the brand calendar', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '40.00']);
    [, $admin] = commerceOperator();

    $this->actingAs($admin)
        ->post(bookPaymentUrl($order), commerceBookingPayload($order, ['receivedOn' => now()->subDays(3)->toDateString()]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->sole();

    expect($payment->received_at->toDateString())->toBe(now()->subDays(3)->toDateString());
});

it('books a payment_reversed order again', function (): void {
    $this->withBrand();
    $order = Order::factory()->paid()->create(['total_gross' => '119.00']);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    commerceBookPayment($order, PaymentMethod::CardTerminal);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->where('method', PaymentMethod::CardTerminal->value)->count())->toBe(1);
});

it('refuses an amount other than the order gross and books nothing', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00']);
    $pending = deferredPendingPayment($order);

    $this->actingAs($admin)
        ->post(bookPaymentUrl($order), commerceBookingPayload($order, ['amount' => '100.00']))
        ->assertSessionHasErrors('amount');

    expect(fn () => commerceBookPayment($order, amount: '118.99'))->toThrow(RuntimeException::class);
    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($pending->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('accepts the amount written without trailing zeros', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00']);

    commerceBookPayment($order, amount: '119');

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('refuses a legacy order and a paid one', function (): void {
    $this->withBrand();
    $legacy = Order::factory()->legacy('eventula', 'purchase:1')->create();
    $paid = Order::factory()->paid()->create();

    expect(fn () => commerceBookPayment($legacy))->toThrow(RuntimeException::class, 'settled outside this instance')
        ->and(fn () => commerceBookPayment($paid))->toThrow(RuntimeException::class, 'already paid');
});

it('records money for a cancelled order as unapplied and leaves the order cancelled', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = deferredCartOrder(['registration'], OrderStatus::Cancelled);
    $expired = deferredPendingPayment($order);
    $expired->forceFill(['status' => PaymentStatus::Expired])->save();

    Event::fake([PaymentUnapplied::class, OrderPaid::class, OrderLineSettled::class]);

    $this->actingAs($admin)
        ->post(bookPaymentUrl($order), commerceBookingPayload($order, ['reference' => 'SPAET']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $payment = Payment::withoutBrandScope()->where('order_id', $order->id)->where('provider', SettlementAccount::PROVIDER_MANUAL)->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($payment->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->reference)->toBe('SPAET')
        ->and($payment->booked_by_user_id)->toBe($admin->id)
        ->and($expired->fresh()->status)->toBe(PaymentStatus::Expired)
        ->and(Payment::withoutBrandScope()->unapplied()->where('order_id', $order->id)->count())->toBe(1);
    Event::assertDispatched(PaymentUnapplied::class, fn (PaymentUnapplied $e): bool => $e->orderId === $order->id
        && $e->paymentId === $payment->id
        && $e->amount === '59.50');
    Event::assertNotDispatched(OrderPaid::class);
    Event::assertNotDispatched(OrderLineSettled::class);
});

it('refuses the same money twice on a cancelled order but records a different transfer', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = deferredCartOrder(['registration'], OrderStatus::Cancelled);

    Event::fake([PaymentUnapplied::class]);

    $post = fn (array $overrides) => $this->actingAs($admin)
        ->postJson(bookPaymentUrl($order), commerceBookingPayload($order, $overrides));

    $post(['reference' => 'RE-1'])->assertRedirect();
    $post(['reference' => 'RE-1'])->assertStatus(422)->assertInvalid(['order']);
    $post(['reference' => 'RE-2'])->assertRedirect();
    $post([])->assertRedirect();
    $post([])->assertStatus(422)->assertInvalid(['order']);

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(3);
    Event::assertDispatchedTimes(PaymentUnapplied::class, 3);
});

it('records an identical booking on a cancelled order as a second transfer after ten minutes', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = deferredCartOrder(['registration'], OrderStatus::Cancelled);

    Event::fake([PaymentUnapplied::class]);

    $post = fn () => $this->actingAs($admin)
        ->postJson(bookPaymentUrl($order), commerceBookingPayload($order, ['reference' => 'RE-9']));

    $post()->assertRedirect();
    $this->travel(9)->minutes();
    $post()->assertStatus(422)->assertInvalid(['order']);
    $this->travel(2)->minutes();
    $post()->assertRedirect();

    expect(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(2);
});

it('refuses a malformed amount from a direct dispatch with a domain error', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '100.00']);

    foreach (['1e2', ' 100', '100.', '1,00', '-100.00', '100.001', ''] as $amount) {
        expect(fn () => commerceBookPayment($order, amount: $amount))->toThrow(RuntimeException::class, 'must equal the order total');
    }

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('403s the booking without the capability', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders']);
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    $this->actingAs($admin)
        ->post(bookPaymentUrl($order), commerceBookingPayload($order))
        ->assertForbidden();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('validates the booking dialog fields', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '119.00']);

    $this->actingAs($admin)
        ->postJson(bookPaymentUrl($order), [])
        ->assertInvalid(['method', 'amount', 'receivedOn']);

    $this->actingAs($admin)
        ->postJson(bookPaymentUrl($order), commerceBookingPayload($order, ['method' => 'bitcoin', 'amount' => '12,5']))
        ->assertInvalid(['method', 'amount']);

    $this->actingAs($admin)
        ->postJson(bookPaymentUrl($order), commerceBookingPayload($order, ['receivedOn' => now()->addDays(2)->toDateString()]))
        ->assertInvalid(['receivedOn']);

    $this->actingAs($admin)
        ->postJson(bookPaymentUrl($order), commerceBookingPayload($order, ['reference' => str_repeat('x', 141)]))
        ->assertInvalid(['reference']);

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('keeps the capability value stable so permissions:sync shows no diff', function (): void {
    expect(BookPayment::capability()->value)->toBe('commerce.book-manual-payment');
});
