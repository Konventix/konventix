<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\BookManualPayment;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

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
    // Until ADR-0080 Task 4 removes the route gate.
    test()->activateFeature('commerce:shop', $brand);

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
