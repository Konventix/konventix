<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Registration\Enums\PaymentStatus as RegistrationPaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;

/**
 * #442: the operator gives up an unpaid transfer or door-payment order.
 * Helpers prefixed `cancelUnpaid*` (Pest helpers are process-global).
 */
function cancelUnpaidUrl(Order $order): string
{
    return "http://admin.commerce.test/admin/orders/{$order->id}/cancel-unpaid";
}

/** A pending cart order waiting on a bank transfer, with one reserved coupon use. */
function cancelUnpaidTransferOrder(string $provider = SettlementAccount::PROVIDER_BANK_TRANSFER): Order
{
    $order = deferredCartOrder(['registration']);
    deferredPendingPayment($order, $provider);

    return $order;
}

function cancelUnpaidReserveUse(Order $order): CouponRedemption
{
    $coupon = Coupon::factory()->create(['starts_at' => now()->subDay()]);
    $code = CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'code' => 'CU'.Str::upper(Str::random(6))]);

    return CouponRedemption::factory()->create([
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Reserved,
        'order_id' => $order->getKey(),
        'registration_id' => null,
        'waitlist_entry_id' => null,
        'discount_net' => '4.20',
        'discount_gross' => '5.00',
        'currency' => 'EUR',
    ]);
}

it('cancels a pending bank-transfer order, expires its payment and releases the reserved coupon use', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = cancelUnpaidTransferOrder();
    $redemption = cancelUnpaidReserveUse($order);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->sole()->status)->toBe(PaymentStatus::Expired)
        ->and($redemption->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and($redemption->fresh()->released_reason)->toBe(CancelUnpaidOrder::REASON_CANCELLED_UNPAID);
});

it('cancels an on-site (Abendkasse) order too and reports it once the transaction has committed', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = cancelUnpaidTransferOrder(SettlementAccount::PROVIDER_ON_SITE);
    $baseline = DB::transactionLevel();
    $levels = [];

    Event::listen(OrderCancelled::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });
    Event::listen(OrderLineCancelled::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    // One OrderCancelled and one OrderLineCancelled, both outside the Action's transaction.
    expect($levels)->toBe([$baseline, $baseline]);
});

it('carries the reason, the actor and the credit note on OrderCancelled', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = cancelUnpaidTransferOrder();
    Invoice::factory()->create(['order_id' => $order->id]);

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    $creditNote = CreditNote::withoutBrandScope()->where('order_id', $order->id)->sole();

    expect($creditNote->reason_code)->toBe(IssueCreditNote::REASON_CANCELLATION);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $e): bool => $e->orderId === $order->id
        && $e->reasonCode === 'cancelled_unpaid'
        && $e->cancelledByUserId === $admin->id
        && $e->creditNoteId === $creditNote->id);
    Event::assertDispatched(OrderLineCancelled::class, fn (OrderLineCancelled $e): bool => $e->orderId === $order->id && $e->reasonCode === 'cancelled_unpaid');
});

it('issues no credit note when no Rechnung was issued', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = cancelUnpaidTransferOrder();

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    expect(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0);
});

it('releases a checked-out cart\'s product stock and marks the cart expired', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $variant = ProductVariant::factory()->for(Product::factory()->create(), 'product')->withCapacity(10)->create();
    $variant->forceFill(['stock_consumed' => 3])->save();
    $cart = Cart::factory()->create(['status' => CartStatus::CheckedOut]);
    CartLine::factory()->forCart($cart)->create([
        'kind' => CartLineKind::Product,
        'ref_id' => $variant->getKey(),
        'quantity' => 3,
        'position' => 1,
    ]);
    $order = Order::factory()->settles('cart', $cart->getKey())->create(['status' => OrderStatus::Pending]);
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'product', 'settles_ref' => $variant->getKey()]);
    $cart->forceFill(['checked_out_order_id' => $order->id])->save();
    deferredPendingPayment($order);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    expect($variant->refresh()->stock_consumed)->toBe(0)
        ->and($cart->refresh()->status)->toBe(CartStatus::Expired);
});

it('refuses a paid order', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = Order::factory()->paid()->create();
    deferredPendingPayment($order);

    $this->actingAs($admin)->postJson(cancelUnpaidUrl($order))->assertStatus(422);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid);
});

it('refuses an order that was settled outside this instance', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = cancelUnpaidTransferOrder();
    $order->forceFill(['legacy_source' => 'eventula', 'legacy_reference' => 'purchase:42'])->save();

    $this->actingAs($admin)->postJson(cancelUnpaidUrl($order))->assertStatus(422);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('refuses a pending hosted-checkout order, which lapses by itself', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $order = deferredCartOrder(['registration']);
    Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'status' => PaymentStatus::Pending,
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);

    $this->actingAs($admin)->postJson(cancelUnpaidUrl($order))->assertStatus(422);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('403s a user without the book-manual-payment capability', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders']);
    $this->withBrand();
    $order = cancelUnpaidTransferOrder();

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertForbidden();

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('offers the button on the order page only for a cancellable order', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $open = cancelUnpaidTransferOrder();
    $paid = Order::factory()->paid()->create();

    $this->actingAs($admin)->get("http://admin.commerce.test/admin/orders/{$open->id}")
        ->assertInertia(fn ($page) => $page->where('canCancelUnpaid', true));
    $this->actingAs($admin)->get("http://admin.commerce.test/admin/orders/{$paid->id}")
        ->assertInertia(fn ($page) => $page->where('canCancelUnpaid', false));
});

/**
 * Registration treats `cancelled_unpaid` like a lapsed payment window: a
 * confirmed registration lapses its payable ("Pay now"), a provisional one
 * is cancelled. Both order shapes.
 */
it('lapses the payable of a confirmed registration on a cancelled cart order, so it can be paid again', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => RegistrationPaymentStatus::Pending]);
    $order = Order::factory()->settles('cart', (string) Str::ulid())->create(['status' => OrderStatus::Pending]);
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registration->id]);
    deferredPendingPayment($order);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    $fresh = $registration->fresh();
    expect($fresh->status)->toBe(RegistrationStatus::Confirmed)
        ->and($fresh->payable_lapsed_at)->not->toBeNull();
});

it('lapses the payable of a confirmed registration on a cancelled direct order', function (): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => RegistrationPaymentStatus::Pending]);
    $order = Order::factory()->settles('registration', $registration->id)->create(['status' => OrderStatus::Pending]);
    deferredPendingPayment($order);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    $fresh = $registration->fresh();
    expect($fresh->status)->toBe(RegistrationStatus::Confirmed)
        ->and($fresh->payable_lapsed_at)->not->toBeNull();
});

it('cancels a provisional registration whose unpaid order is cancelled', function (string $shape): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $registration = Registration::factory()->approved()->create();

    if ($shape === 'direct') {
        $order = Order::factory()->settles('registration', $registration->id)->create(['status' => OrderStatus::Pending]);
    } else {
        $order = Order::factory()->settles('cart', (string) Str::ulid())->create(['status' => OrderStatus::Pending]);
        OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registration->id]);
    }

    deferredPendingPayment($order);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled);
})->with(['direct', 'cart']);

it('leaves a confirmed paid registration untouched when an unpaid order that settles it is cancelled', function (string $shape): void {
    [, $admin] = commerceOperator();
    $this->withBrand();
    $registration = Registration::factory()->confirmed()->create(['payment_status' => RegistrationPaymentStatus::Paid]);

    if ($shape === 'direct') {
        $order = Order::factory()->settles('registration', $registration->id)->create(['status' => OrderStatus::Pending]);
    } else {
        $order = Order::factory()->settles('cart', (string) Str::ulid())->create(['status' => OrderStatus::Pending]);
        OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registration->id]);
    }

    deferredPendingPayment($order);

    $this->actingAs($admin)->post(cancelUnpaidUrl($order))->assertRedirect();

    $fresh = $registration->fresh();
    expect($fresh->status)->toBe(RegistrationStatus::Confirmed)
        ->and($fresh->payment_status)->toBe(RegistrationPaymentStatus::Paid)
        ->and($fresh->payable_lapsed_at)->toBeNull();
})->with(['direct', 'cart']);
