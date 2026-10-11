<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ChangeCartLineQuantity;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\RemoveCartLine;
use Konventix\Commerce\Actions\RestoreCartLine;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Queries\CartVariantsQuery;
use Konventix\Commerce\Queries\MyCartQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0015 for the buyer's cart (spec §3.2, Part D2): the six cart Actions
 * hold `Capability::Authenticated` and refuse everybody but the cart's
 * payer; `MyCartQuery` shows a payer only their own cart.
 *
 * Helper names prefixed `cartAuth*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function cartAuthBrand(Brand $brand): Brand
{
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

function cartAuthVariant(int $capacity = 10, bool $published = true): ProductVariant
{
    $product = $published
        ? Product::factory()->published()->create(['unit_amount_net' => '10.00'])
        : Product::factory()->create(['unit_amount_net' => '10.00']);

    return ProductVariant::factory()->for($product, 'product')->withCapacity($capacity)->create();
}

function cartAuthCart(User $payer): Cart
{
    return Cart::factory()->forPayer((string) $payer->getKey())->create();
}

// --- OpenCart ---------------------------------------------------------------

it('refuses OpenCart for somebody else\'s payer id', function (): void {
    $brand = $this->withBrand();

    commerceAssertDenied(OpenCart::class, $brand->getKey(), (string) User::factory()->create()->getKey());
});

it('opens the payer\'s own cart through the dispatcher and returns the same cart the second time', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);

    $first = app(ActionDispatcher::class)->dispatch(OpenCart::class, $brand->getKey(), (string) $user->getKey());
    $second = app(ActionDispatcher::class)->dispatch(OpenCart::class, $brand->getKey(), (string) $user->getKey());

    expect($first)->toBeInstanceOf(Cart::class)
        ->and($first->payer_user_id)->toBe((string) $user->getKey())
        ->and($first->brand_id)->toBe($brand->getKey())
        ->and($second->getKey())->toBe($first->getKey());
});

it('lets a system actor open a cart for a payer, and keeps the static shim working', function (): void {
    $brand = $this->withBrand();
    $payer = User::factory()->create();

    $viaSystem = app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->dispatch(OpenCart::class, $brand->getKey(), (string) $payer->getKey());
    $viaShim = app(OpenCart::class)->handle($brand->getKey(), (string) $payer->getKey());

    expect($viaShim->getKey())->toBe($viaSystem->getKey());
});

// --- AddProductToCart -------------------------------------------------------

it('refuses AddProductToCart on somebody else\'s cart', function (): void {
    $this->withBrand();
    $cart = cartAuthCart(User::factory()->create());

    commerceAssertDenied(AddProductToCart::class, $cart, cartAuthVariant(), 1);
});

it('lets the payer add a product through the dispatcher', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $cart = cartAuthCart($user);
    $variant = cartAuthVariant(10);
    $this->actingAs($user);

    $line = app(ActionDispatcher::class)->dispatch(AddProductToCart::class, $cart, $variant, 3);

    expect($line->quantity)->toBe(3)
        ->and($variant->fresh()->stock_consumed)->toBe(3);
});

// --- ChangeCartLineQuantity -------------------------------------------------

it('refuses ChangeCartLineQuantity on a line of somebody else\'s cart', function (): void {
    $this->withBrand();
    $owner = User::factory()->create();
    $cart = cartAuthCart($owner);
    $line = app(AddProductToCart::class)->handle($cart, cartAuthVariant(), 1);

    commerceAssertDenied(ChangeCartLineQuantity::class, $line, 4);

    expect($line->fresh()->quantity)->toBe(1);
});

it('lets the payer change a line quantity through the dispatcher', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $cart = cartAuthCart($user);
    $variant = cartAuthVariant(10);
    $line = app(AddProductToCart::class)->handle($cart, $variant, 2);
    $this->actingAs($user);

    app(ActionDispatcher::class)->dispatch(ChangeCartLineQuantity::class, $line, 5);

    expect($line->fresh()->quantity)->toBe(5)
        ->and($variant->fresh()->stock_consumed)->toBe(5);
});

// --- RemoveCartLine / RestoreCartLine ---------------------------------------

it('refuses RemoveCartLine on a line of somebody else\'s cart', function (): void {
    $this->withBrand();
    $cart = cartAuthCart(User::factory()->create());
    $line = CartLine::factory()->forCart($cart)->registration()->create();

    commerceAssertDenied(RemoveCartLine::class, $line);

    expect($line->fresh()->removed_at)->toBeNull();
});

it('lets the payer remove a product line and releases its stock', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $cart = cartAuthCart($user);
    $variant = cartAuthVariant(10);
    $line = app(AddProductToCart::class)->handle($cart, $variant, 4);
    $this->actingAs($user);

    app(ActionDispatcher::class)->dispatch(RemoveCartLine::class, $line);

    expect(CartLine::query()->whereKey($line->getKey())->exists())->toBeFalse()
        ->and($variant->fresh()->stock_consumed)->toBe(0);
});

it('refuses RestoreCartLine on a line of somebody else\'s cart', function (): void {
    $this->withBrand();
    $cart = cartAuthCart(User::factory()->create());
    $line = CartLine::factory()->forCart($cart)->registration()->create(['removed_at' => now()]);

    commerceAssertDenied(RestoreCartLine::class, $line);

    expect($line->fresh()->removed_at)->not->toBeNull();
});

it('lets the payer remove and restore a registration line through the dispatcher', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $cart = cartAuthCart($user);
    $line = CartLine::factory()->forCart($cart)->registration()->create();
    $this->actingAs($user);

    app(ActionDispatcher::class)->dispatch(RemoveCartLine::class, $line);
    expect($line->fresh()->removed_at)->not->toBeNull();

    app(ActionDispatcher::class)->dispatch(RestoreCartLine::class, $line->fresh());
    expect($line->fresh()->removed_at)->toBeNull();
});

// --- PlaceOrderFromCart -----------------------------------------------------

it('refuses PlaceOrderFromCart on somebody else\'s cart and places no order', function (): void {
    cartAuthBrand($this->withBrand());
    $owner = User::factory()->create();
    $cart = cartAuthCart($owner);
    app(AddProductToCart::class)->handle($cart, cartAuthVariant(), 1);
    $account = cartCheckoutAccount();

    commerceAssertDenied(PlaceOrderFromCart::class, $cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($owner));

    expect(Order::query()->count())->toBe(0)
        ->and($cart->fresh()->status)->toBe(CartStatus::Open);
});

it('lets the payer check a cart out through the dispatcher', function (): void {
    cartAuthBrand($this->withBrand());
    $user = User::factory()->create();
    $cart = cartAuthCart($user);
    app(AddProductToCart::class)->handle($cart, cartAuthVariant(), 2);
    $account = cartCheckoutAccount();
    $this->actingAs($user);

    $redirect = app(ActionDispatcher::class)->dispatch(
        PlaceOrderFromCart::class,
        $cart->fresh(),
        $account,
        cartCheckoutReturnUrl(),
        cartCheckoutBillingParty($user),
    );

    expect($redirect->url)->toBe('https://checkout.stripe.test/cart-session')
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut)
        ->and(Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->getKey())->count())->toBe(1);
});

// --- Queries ----------------------------------------------------------------

it('shows a payer only their own open cart', function (): void {
    $this->withBrand();
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $cart = cartAuthCart($owner);

    $this->actingAs($owner);
    expect(app(ActionDispatcher::class)->query(MyCartQuery::class)->pluck('id')->all())->toBe([$cart->getKey()]);

    $this->actingAs($other);
    expect(app(ActionDispatcher::class)->query(MyCartQuery::class)->exists())->toBeFalse()
        ->and(fn () => app(ActionDispatcher::class)->query(MyCartQuery::class)->firstOrFail())->toThrow(ModelNotFoundException::class);
});

it('keeps a checked-out cart out of the plain read and in the checkout read — of its payer only', function (): void {
    $this->withBrand();
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $cart = Cart::factory()->forPayer((string) $owner->getKey())->create(['status' => CartStatus::CheckedOut]);

    $this->actingAs($owner);
    expect(app(ActionDispatcher::class)->query(MyCartQuery::class)->exists())->toBeFalse()
        ->and(app(ActionDispatcher::class)->query(MyCartQuery::class, true)->pluck('id')->all())->toBe([$cart->getKey()]);

    $this->actingAs($other);
    expect(app(ActionDispatcher::class)->query(MyCartQuery::class, true)->exists())->toBeFalse();
});

it('shows a system actor no cart at all', function (): void {
    $this->withBrand();
    cartAuthCart(User::factory()->create());

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    expect($system->query(MyCartQuery::class)->exists())->toBeFalse()
        ->and($system->query(MyCartQuery::class, true)->exists())->toBeFalse();
});

it('refuses both cart Queries to a guest', function (): void {
    $this->withBrand();

    expect(fn () => app(ActionDispatcher::class)->query(MyCartQuery::class))->toThrow(MissingActor::class);
});

it('reads variants by id, optionally only those of a published product', function (): void {
    $this->withBrand();
    $published = cartAuthVariant(5, published: true);
    $draft = cartAuthVariant(5, published: false);
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);
    $ids = [$published->getKey(), $draft->getKey()];

    expect($dispatcher->query(CartVariantsQuery::class, $ids)->count())->toBe(2)
        ->and($dispatcher->query(CartVariantsQuery::class, $ids, true)->pluck('id')->all())->toBe([$published->getKey()])
        ->and($dispatcher->query(CartVariantsQuery::class, [])->exists())->toBeFalse();
});
