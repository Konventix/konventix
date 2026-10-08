<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\BookManualPayment;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0080 point 3: a brand with no payer-selectable settlement account —
 * the `manual` provider, "booking a bank transfer by hand" — checks out in
 * the cart "as instructed". The order is placed without a payment, a person
 * books it, and no sweep cancels it.
 *
 * Helper names prefixed `manualCheckout*` — Pest helpers are process-global.
 */
function manualCheckoutBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::query()->first() ?? Operator::factory()->create())->save();

    return $brand;
}

function manualCheckoutCart(Brand $brand, string $payerUserId): Cart
{
    $cart = OpenCart::for($brand->getKey(), $payerUserId);
    CartLine::factory()->forCart($cart)->registration()->create([
        'ref_id' => (string) Str::ulid(),
        'label' => 'Season Pass',
        'unit_amount_net' => '20.00',
        'quantity' => 1,
        'position' => 1,
    ]);

    return $cart->fresh();
}

it('checks out a manual-only brand\'s cart as instructed and the sweep leaves the order alone', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    $cart = manualCheckoutCart($brand, $user->getKey());

    $this->actingAs($user)
        ->post('/cart/choose', ['account' => SettlementAccount::PROVIDER_MANUAL])
        ->assertRedirect('/cart/confirm');

    $this->actingAs($user)
        ->get('/cart/confirm')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->where('account.provider', SettlementAccount::PROVIDER_MANUAL)
            ->where('account.id', SettlementAccount::PROVIDER_MANUAL));

    $this->actingAs($user)
        ->post('/cart/checkout', ['account' => SettlementAccount::PROVIDER_MANUAL])
        ->assertRedirectContains('/my/orders/');

    $order = Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0)
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut)
        ->and(app(PaymentWindow::class)->endsFor($order))->toBeNull();

    $this->travel(Cart::CHECKOUT_GRACE_MINUTES + 120)->minutes();
    app(ExpireCarts::class)->handle();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut);
});

it('lets the console book a cart order placed as instructed', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    $cart = manualCheckoutCart($brand, $user->getKey());

    app(PlaceOrderFromCart::class)->handle($cart, null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->where('settles_type', 'cart')->sole();
    app(BookManualPayment::class)->handle($order);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

/**
 * A real `on_payment` registration settled into the cart of a manual-only
 * brand, checked out as instructed, ready to be booked.
 *
 * @return array{0: Order, 1: Registration}
 */
function manualCheckoutPlacedRegistration(): array
{
    manualCheckoutBrand();
    $user = User::factory()->create();
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced()
        ->create();
    $registration = app(SubmitRegistration::class)->handle(
        $type,
        $user->getKey(),
        new SubmitRegistrationData(organizationName: null, billingRecipientName: null, billingEmail: null),
    );
    $cart = Cart::query()->where('payer_user_id', $user->getKey())->sole();

    app(PlaceOrderFromCart::class)->handle($cart, null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    return [Order::query()->where('settles_type', 'cart')->sole(), $registration];
}

it('confirms the registrations of a cart order the console books as instructed', function (): void {
    [$order, $registration] = manualCheckoutPlacedRegistration();
    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Pending);

    app(BookManualPayment::class)->handle($order);

    expect($registration->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Confirmed);
});

it('emits one OrderLineSettled per cart line when the console books a manual cart order', function (): void {
    [$order, $registration] = manualCheckoutPlacedRegistration();
    Event::fake([OrderLineSettled::class]);

    app(BookManualPayment::class)->handle($order);

    Event::assertDispatchedTimes(OrderLineSettled::class, 1);
    Event::assertDispatched(OrderLineSettled::class, fn (OrderLineSettled $event): bool => $event->orderId === $order->id
        && $event->kind === 'registration'
        && $event->refId === $registration->id);
});

it('refuses to check out as instructed when the brand offers a payment account', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    $cart = manualCheckoutCart($brand, $user->getKey());
    cartCheckoutAccount();

    $this->actingAs($user)
        ->post('/cart/choose', ['account' => SettlementAccount::PROVIDER_MANUAL])
        ->assertSessionHasErrors('account');

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart, null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user)))
        ->toThrow(CartCheckoutRefusedException::class);

    expect(Order::query()->count())->toBe(0);
});

it('offers no payment account on the cart page of a manual-only brand, which is what shows the manual option', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    manualCheckoutCart($brand, $user->getKey());

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Show')
            ->where('cart.accounts', []));
});

it('mails a manual cart payer no payment link and no reservation deadline', function (): void {
    Queue::fake();
    $brand = manualCheckoutBrand();
    $user = orderMailsRecipient($brand->getKey());
    manualCheckoutCart($brand, $user->getKey());

    $this->actingAs($user)->post('/cart/choose', ['account' => SettlementAccount::PROVIDER_MANUAL]);
    $this->actingAs($user)->post('/cart/checkout', ['account' => SettlementAccount::PROVIDER_MANUAL])
        ->assertRedirectContains('/my/orders/');

    $job = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.order-confirmation',
    )->sole();
    $payload = $job->message->payload->toArray();

    expect($payload['payUrl'])->toBeNull()
        ->and($payload['reservationUntil'])->toBeNull();
});

it('refuses manual posted at checkout after a real account was chosen', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    manualCheckoutCart($brand, $user->getKey());
    $account = cartCheckoutAccount();

    $this->actingAs($user)->post('/cart/choose', ['account' => $account->getKey()])->assertRedirect('/cart/confirm');
    $this->actingAs($user)->post('/cart/checkout', ['account' => SettlementAccount::PROVIDER_MANUAL])
        ->assertSessionHasErrors('account');

    expect(Order::query()->count())->toBe(0);
});

it('refuses manual at checkout once the brand connected an account between the steps', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    manualCheckoutCart($brand, $user->getKey());

    $this->actingAs($user)->post('/cart/choose', ['account' => SettlementAccount::PROVIDER_MANUAL])->assertRedirect('/cart/confirm');
    cartCheckoutAccount();

    $this->actingAs($user)->post('/cart/checkout', ['account' => SettlementAccount::PROVIDER_MANUAL])
        ->assertSessionHasErrors('account');

    expect(Order::query()->count())->toBe(0);
});

it('reuses the same order when a manual cart is checked out again', function (): void {
    $brand = manualCheckoutBrand();
    $user = User::factory()->create();
    $cart = manualCheckoutCart($brand, $user->getKey());

    app(PlaceOrderFromCart::class)->handle($cart, null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));
    $again = app(PlaceOrderFromCart::class)->handle($cart->fresh(), null, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->sole();

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($again->paymentId)->toBeNull()
        ->and($again->url)->toContain($order->id);
});
