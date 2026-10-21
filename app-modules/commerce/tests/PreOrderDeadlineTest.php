<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ChangeCartLineQuantity;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Exceptions\PreOrderClosedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * F5a (D-COM-33): the pre-order deadline of a product — its own, else its
 * category's default — is enforced when something is put into the cart and
 * again at checkout, and shown in the shop. Helper names are prefixed
 * `preOrder*` (Pest helpers are process-global, .ai/rules/tests.md);
 * `cartCheckoutAccount()` and friends live in this module's Helpers.php.
 */
function preOrderBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

/**
 * A published product with one variant. `$deadline` is the product's own,
 * `$categoryDeadline` the default of the category it sits in (none when null).
 */
function preOrderVariant(?CarbonInterface $deadline = null, ?CarbonInterface $categoryDeadline = null, bool $categorised = false): ProductVariant
{
    $category = $categorised || $categoryDeadline !== null
        ? ProductCategory::factory()->create(['default_pre_order_deadline_at' => $categoryDeadline])
        : null;

    $product = Product::factory()->published()->create([
        'name' => 'Club Mate Kasten',
        'unit_amount_net' => '10.00',
        'category_id' => $category?->getKey(),
        'pre_order_deadline_at' => $deadline,
    ]);

    return ProductVariant::factory()->for($product, 'product')->withCapacity(20)->create();
}

it('adds a product with no deadline at all', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $variant = preOrderVariant();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    $line = app(AddProductToCart::class)->handle($cart, $variant, 2);

    expect($line->quantity)->toBe(2);
});

it('refuses to add a product past its own deadline and consumes nothing', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $variant = preOrderVariant(deadline: now()->subMinute());
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(PreOrderClosedException::class, 'Club Mate Kasten');

    expect(CartLine::query()->count())->toBe(0)
        ->and($variant->fresh()->stock_consumed)->toBe(0);
});

it('lets a product with a deadline still to come be added', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $variant = preOrderVariant(deadline: now()->addDay());
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    expect(app(AddProductToCart::class)->handle($cart, $variant, 1)->quantity)->toBe(1);
});

it('closes at the deadline instant itself, like the end of a sales window', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $deadline = now()->addHour()->startOfSecond();
    $variant = preOrderVariant(deadline: $deadline);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    $this->travelTo($deadline->copy()->subSecond());
    expect(app(AddProductToCart::class)->handle($cart, $variant, 1)->quantity)->toBe(1);

    $this->travelTo($deadline);
    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(PreOrderClosedException::class);
});

it('inherits the category default when the product names no deadline', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $closed = preOrderVariant(categoryDeadline: now()->subDay());
    $open = preOrderVariant(categoryDeadline: now()->addDay());
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $closed, 1))
        ->toThrow(PreOrderClosedException::class);

    expect(app(AddProductToCart::class)->handle($cart, $open, 1)->quantity)->toBe(1);
});

it('lets a product deadline override the category default, in both directions', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    // Category closed, product still open: the product's own deadline wins.
    $reopened = preOrderVariant(deadline: now()->addDay(), categoryDeadline: now()->subDay());
    // Category open, product closed: the product's own deadline wins.
    $closedEarly = preOrderVariant(deadline: now()->subHour(), categoryDeadline: now()->addDay());
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    expect(app(AddProductToCart::class)->handle($cart, $reopened, 1)->quantity)->toBe(1);

    expect(fn () => app(AddProductToCart::class)->handle($cart, $closedEarly, 1))
        ->toThrow(PreOrderClosedException::class);
});

it('puts the closed product\'s name and moment into the message', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $deadline = now()->subDay()->startOfMinute();
    $variant = preOrderVariant(deadline: $deadline);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    try {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
        $this->fail('The add should have been refused.');
    } catch (PreOrderClosedException $e) {
        expect($e->getMessage())->toContain('Club Mate Kasten')
            // The operator's date format, on the brand's clock.
            ->and($e->getMessage())->toContain($deadline->format('Y'))
            ->and($e->deadline->utc()->toIso8601String())->toBe($deadline->utc()->toIso8601String());
    }
});

it('answers the store endpoint with an error on the quantity field', function (): void {
    preOrderBrand();
    $user = User::factory()->create();
    $variant = preOrderVariant(deadline: now()->subMinute());

    $this->actingAs($user)
        ->post('/cart/lines', ['variantId' => $variant->getKey(), 'quantity' => 1])
        ->assertRedirect()
        ->assertSessionHasErrors('quantity');

    expect(session('errors')->get('quantity')[0])->toContain('Club Mate Kasten')
        ->and(CartLine::query()->count())->toBe(0);
});

it('refuses an increase of a line after the deadline but lets units go back', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $deadline = now()->addHour()->startOfSecond();
    $variant = preOrderVariant(deadline: $deadline);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    $line = app(AddProductToCart::class)->handle($cart, $variant, 3);

    $this->travelTo($deadline->copy()->addMinute());

    expect(fn () => app(ChangeCartLineQuantity::class)->handle($line->fresh(), 4))
        ->toThrow(PreOrderClosedException::class);

    expect($line->fresh()->quantity)->toBe(3);

    app(ChangeCartLineQuantity::class)->handle($line->fresh(), 1);

    expect($line->fresh()->quantity)->toBe(1)
        ->and($variant->fresh()->stock_consumed)->toBe(1);
});

it('refuses the checkout of a line whose deadline passed while it sat in the cart, and places no order', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $deadline = now()->addHour()->startOfSecond();
    $variant = preOrderVariant(deadline: $deadline);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 2);
    $account = cartCheckoutAccount();

    $this->travelTo($deadline->copy()->addMinute());

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user)))
        ->toThrow(PreOrderClosedException::class, 'Club Mate Kasten');

    expect(Order::query()->count())->toBe(0)
        ->and(Cart::query()->sole()->isOpen())->toBeTrue();
});

it('sends the buyer back to the cart with the reason when the checkout endpoint meets a closed deadline', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $deadline = now()->addHour()->startOfSecond();
    $variant = preOrderVariant(deadline: $deadline);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    $account = cartCheckoutAccount();

    $this->actingAs($user)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');

    $this->travelTo($deadline->copy()->addMinute());

    $this->actingAs($user)
        ->post('/cart/checkout', ['account' => $account->id])
        ->assertRedirect('/cart');

    expect(Order::query()->count())->toBe(0);
});

it('marks the closed line on the cart page', function (): void {
    $brand = preOrderBrand();
    $user = User::factory()->create();
    $deadline = now()->addHour()->startOfSecond();
    $variant = preOrderVariant(deadline: $deadline);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.lines.0.preOrderClosed', false));

    $this->travelTo($deadline->copy()->addMinute());

    $this->actingAs($user)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.lines.0.preOrderClosed', true));
});

it('shows the effective deadline and its live state in the shop', function (): void {
    preOrderBrand();
    $deadline = now()->addHour()->startOfSecond();
    preOrderVariant(deadline: $deadline);

    $this->get('/shop')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('shop/Index')
            ->where('products.0.preOrderDeadlineAt', $deadline->toIso8601String())
            ->where('products.0.preOrderClosed', false));

    // The snapshot is cached; the flag is not.
    $this->travelTo($deadline->copy()->addMinute());

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.0.preOrderDeadlineAt', $deadline->toIso8601String())
            ->where('products.0.preOrderClosed', true));
});

it('shows the category default as the product\'s deadline on the product page', function (): void {
    preOrderBrand();
    $deadline = now()->addDay()->startOfSecond();
    $variant = preOrderVariant(categoryDeadline: $deadline);

    $this->get('/shop/'.$variant->product->slug)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('shop/Show')
            ->where('product.preOrderDeadlineAt', $deadline->toIso8601String())
            ->where('product.preOrderClosed', false));
});

it('shows no deadline for a product without one', function (): void {
    preOrderBrand();
    preOrderVariant();

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.0.preOrderDeadlineAt', null)
            ->where('products.0.preOrderClosed', false));
});
