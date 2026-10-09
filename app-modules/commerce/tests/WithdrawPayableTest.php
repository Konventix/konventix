<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\CartExpired;
use Konventix\Commerce\Events\CartLineExpired;
use Konventix\Commerce\Events\CartLineRemoved;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0081 (§4.4): ending a registration withdraws its open payable.
 *
 * Helper names prefixed `withdrawPayable`: Pest helpers are process-global.
 */
function withdrawPayableCancelled(string $registrationId): RegistrationCancelled
{
    return new RegistrationCancelled($registrationId, null, 'registrant-withdrew', now()->toIso8601String());
}

function withdrawPayableCartOrder(string $registrationId, bool $withProduct = false): Order
{
    $order = Order::factory()->settles('cart', (string) Str::ulid())->create();

    OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'settles_kind' => 'registration',
        'settles_ref' => $registrationId,
    ]);

    if ($withProduct) {
        OrderLine::factory()->forOrder($order)->create([
            'position' => 2,
            'settles_kind' => 'product',
            'settles_ref' => (string) Str::ulid(),
        ]);
    }

    return $order;
}

it('removes the live cart line of a cancelled registration for good, leaving the other lines', function (): void {
    $this->withBrand();
    Event::fake([CartLineRemoved::class]);

    $cart = Cart::factory()->create();
    $line = CartLine::factory()->forCart($cart)->registration()->create(['position' => 0]);
    $other = CartLine::factory()->forCart($cart)->create(['position' => 1]);

    event(withdrawPayableCancelled($line->ref_id));

    expect(CartLine::withoutBrandScope()->whereKey($line->id)->exists())->toBeFalse()
        ->and(CartLine::withoutBrandScope()->whereKey($other->id)->exists())->toBeTrue();
    Event::assertNotDispatched(CartLineRemoved::class);
});

it('cancels a pending direct registration order', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->settles('registration', $registrationId)->create();

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);

    event(withdrawPayableCancelled($registrationId));

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $event): bool => $event->orderId === $order->id && $event->reasonCode === 'registration_cancelled');
});

it('cancels a pending cart order that settles only the registration, line by line', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = withdrawPayableCartOrder($registrationId);

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);

    event(withdrawPayableCancelled($registrationId));

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $event): bool => $event->orderId === $order->id && $event->reasonCode === 'registration_cancelled');
    Event::assertDispatched(OrderLineCancelled::class, fn (OrderLineCancelled $event): bool => $event->orderId === $order->id
        && $event->kind === CartLineKind::Registration->value
        && $event->refId === $registrationId
        && $event->reasonCode === 'registration_cancelled');
});

it('leaves a mixed cart order pending and logs a warning', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = withdrawPayableCartOrder($registrationId, withProduct: true);

    Event::fake([OrderCancelled::class, OrderLineCancelled::class]);
    Log::spy();

    event(withdrawPayableCancelled($registrationId));

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
    Event::assertNotDispatched(OrderCancelled::class);
    Log::shouldHaveReceived('warning')->once();
});

it('treats a rejected registration like a cancelled one', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->settles('registration', $registrationId)->create();
    $line = CartLine::factory()->forCart(Cart::factory()->create())->registration()->create(['ref_id' => (string) Str::ulid()]);

    event(new RegistrationRejected($registrationId, (string) Str::ulid(), 'not-eligible', now()->toIso8601String()));
    event(new RegistrationRejected($line->ref_id, (string) Str::ulid(), 'not-eligible', now()->toIso8601String()));

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(CartLine::withoutBrandScope()->whereKey($line->id)->exists())->toBeFalse();
});

it('never touches a paid order', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->settles('registration', $registrationId)->paid()->create();
    $cartOrder = withdrawPayableCartOrder($registrationId);
    $cartOrder->forceFill(['status' => OrderStatus::Paid])->save();

    Event::fake([OrderCancelled::class]);

    event(withdrawPayableCancelled($registrationId));

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($cartOrder->fresh()->status)->toBe(OrderStatus::Paid);
    Event::assertNotDispatched(OrderCancelled::class);
});

it('cancels the registration exactly once when cancelling it withdraws its order', function (): void {
    $this->withBrand();

    $quota = Quota::factory()->withCapacity(5)->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach($quota);

    $registration = app(SubmitRegistration::class)->handle(
        $type,
        (string) Str::ulid(),
        new SubmitRegistrationData(organizationName: null, billingRecipientName: null, billingEmail: null),
    );
    $order = withdrawPayableCartOrder($registration->id);

    $cancellations = 0;
    Event::listen(RegistrationCancelled::class, function () use (&$cancellations): void {
        $cancellations++;
    });

    (new CancelRegistration)->handle($registration, (string) Str::ulid(), 'registrant-withdrew');

    expect($cancellations)->toBe(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($quota->fresh()->consumed)->toBe(0);
});

it('cancels an invoiced bank-transfer order with a credit note and expires its transfer row', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->settles('registration', $registrationId)->create();
    Invoice::factory()->forOrder($order)->create();
    $transfer = Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER,
        'status' => PaymentStatus::Pending,
        'amount' => (string) $order->total_gross,
        'currency' => $order->currency,
    ]);

    $cancelled = null;
    Event::listen(OrderCancelled::class, function (OrderCancelled $event) use (&$cancelled): void {
        $cancelled = $event;
    });

    event(withdrawPayableCancelled($registrationId));

    $creditNote = CreditNote::withoutBrandScope()->where('order_id', $order->id)->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($creditNote->reason_code)->toBe(IssueCreditNote::REASON_CANCELLATION)
        ->and($cancelled?->creditNoteId)->toBe($creditNote->id)
        ->and($transfer->fresh()->status)->toBe(PaymentStatus::Expired);
});

it('cancels an invoice-settled registration cart order with a credit note', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = withdrawPayableCartOrder($registrationId);
    Invoice::factory()->forOrder($order)->create();

    $cancelled = null;
    Event::listen(OrderCancelled::class, function (OrderCancelled $event) use (&$cancelled): void {
        $cancelled = $event;
    });

    event(withdrawPayableCancelled($registrationId));

    $creditNote = CreditNote::withoutBrandScope()->where('order_id', $order->id)->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($cancelled?->creditNoteId)->toBe($creditNote->id);
});

it('cancels a never-invoiced order without a credit note', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->settles('registration', $registrationId)->create();

    event(withdrawPayableCancelled($registrationId));

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0);
});

it('keeps the history line of a paid checked-out cart when its registration is cancelled later', function (): void {
    $this->withBrand();
    $cart = Cart::factory()->create();
    $line = CartLine::factory()->forCart($cart)->registration()->create(['position' => 0]);
    $order = Order::factory()->settles('cart', $cart->id)->paid()->create();
    $cart->forceFill(['status' => CartStatus::CheckedOut, 'checked_out_order_id' => $order->id])->save();

    event(withdrawPayableCancelled($line->ref_id));

    expect(CartLine::withoutBrandScope()->whereKey($line->id)->exists())->toBeTrue()
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut);
});

it('ends the checked-out cart of a withdrawn cart order without cart events', function (): void {
    $this->withBrand();
    $cart = Cart::factory()->create();
    $line = CartLine::factory()->forCart($cart)->registration()->create(['position' => 0]);
    $order = Order::factory()->settles('cart', $cart->id)->create();
    OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'settles_kind' => 'registration',
        'settles_ref' => $line->ref_id,
    ]);
    $cart->forceFill(['status' => CartStatus::CheckedOut, 'checked_out_order_id' => $order->id])->save();

    Event::fake([CartLineExpired::class, CartExpired::class]);

    event(withdrawPayableCancelled($line->ref_id));

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($cart->fresh()->status)->toBe(CartStatus::Expired)
        ->and(CartLine::withoutBrandScope()->whereKey($line->id)->exists())->toBeFalse();
    Event::assertNotDispatched(CartLineExpired::class);
    Event::assertNotDispatched(CartExpired::class);
});
