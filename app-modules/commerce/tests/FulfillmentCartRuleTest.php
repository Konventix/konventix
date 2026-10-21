<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\FulfillmentRefusal;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * F5b (D-COM-21, ADR-0087 point 1): a cart and its order hold exactly one
 * fulfillment type, `none` included — and for `pickup_at_event` one event.
 * Every pairing of what is in the cart and what is added is pinned below; a
 * cart the registration form mixed is refused at checkout. Fixtures are the
 * `fulfillment*` helpers in this module's Helpers.php.
 */

/**
 * Each kind of thing a cart can hold, keyed by a short name: the variant to
 * add (or a registration line to place), built for one buyer.
 *
 * @return array{0: User, 1: Cart, 2: array<string, ProductVariant|null>}
 */
function fulfillmentRuleFixture(): array
{
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $eventA = (string) Str::ulid();
    $eventB = (string) Str::ulid();

    foreach ([$eventA, $eventB] as $eventId) {
        fulfillmentPickupPoint($eventId);
        fulfillmentTicket($eventId, (string) $buyer->getKey());
    }

    $cart = app(OpenCart::class)->handle((string) $brand->getKey(), (string) $buyer->getKey());

    return [$buyer, $cart, [
        'none' => fulfillmentVariant(FulfillmentType::None),
        'pickup' => fulfillmentVariant(FulfillmentType::Pickup),
        'event-a' => fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventA),
        'event-a-too' => fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventA, ['name' => 'Cola']),
        'event-b' => fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventB, ['name' => 'Wasser']),
        'registration' => null,
    ]];
}

function fulfillmentRulePut(Cart $cart, ?ProductVariant $variant): void
{
    if ($variant === null) {
        CartLine::factory()->forCart($cart)->registration()->create(['label' => 'Ticket']);

        return;
    }

    app(AddProductToCart::class)->handle($cart, $variant, 1);
}

dataset('fulfillment pairings', [
    // [in the cart, added, accepted, refusal]
    'none + none' => ['none', 'none', true, null],
    'registration + none' => ['registration', 'none', true, null],
    'pickup + pickup' => ['pickup', 'pickup', true, null],
    'event + same event' => ['event-a', 'event-a-too', true, null],
    'none + pickup' => ['none', 'pickup', false, FulfillmentRefusal::Mixed],
    'none + event' => ['none', 'event-a', false, FulfillmentRefusal::Mixed],
    'registration + pickup' => ['registration', 'pickup', false, FulfillmentRefusal::Mixed],
    'registration + event' => ['registration', 'event-a', false, FulfillmentRefusal::Mixed],
    'pickup + none' => ['pickup', 'none', false, FulfillmentRefusal::Mixed],
    'pickup + event' => ['pickup', 'event-a', false, FulfillmentRefusal::Mixed],
    'event + none' => ['event-a', 'none', false, FulfillmentRefusal::Mixed],
    'event + pickup' => ['event-a', 'pickup', false, FulfillmentRefusal::Mixed],
    'event + other event' => ['event-a', 'event-b', false, FulfillmentRefusal::OtherEvent],
]);

it('lets a product into the cart only with the cart\'s one fulfillment target', function (string $held, string $added, bool $accepted, ?FulfillmentRefusal $refusal): void {
    [, $cart, $things] = fulfillmentRuleFixture();

    fulfillmentRulePut($cart, $things[$held]);
    $before = CartLine::query()->count();
    $variant = $things[$added];

    if ($accepted) {
        // A second add of the same variant merges into its line.
        app(AddProductToCart::class)->handle($cart, $variant, 1);

        expect((int) CartLine::query()->sum('quantity'))->toBe($before + 1);

        return;
    }

    try {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
        $this->fail('The add should have been refused.');
    } catch (FulfillmentRefusedException $e) {
        expect($e->reason)->toBe($refusal)
            ->and($e->getMessage())->toContain($variant->product->name)
            ->and($e->getMessage())->toContain('Complete or empty your cart first');
    }

    // Nothing was written and no stock was taken.
    expect(CartLine::query()->count())->toBe($before)
        ->and($variant->fresh()->stock_consumed)->toBe(0);
})->with('fulfillment pairings');

it('lets anything into an empty cart that may be ordered', function (string $kind): void {
    [, $cart, $things] = fulfillmentRuleFixture();

    expect(app(AddProductToCart::class)->handle($cart, $things[$kind], 2)->quantity)->toBe(2);
})->with(['none', 'pickup', 'event-a']);

it('never sells shipping, which is an enum case only', function (): void {
    [, $cart] = fulfillmentRuleFixture();
    $poster = fulfillmentVariant(FulfillmentType::Shipping);

    expect(fn () => app(AddProductToCart::class)->handle($cart, $poster, 1))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::NotAvailable));

    expect(CartLine::query()->count())->toBe(0);
});

it('tells the shop buyer on the quantity field, with the way out', function (): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things['none']);

    $this->actingAs($buyer)
        ->post('/cart/lines', ['variantId' => $things['event-a']->getKey(), 'quantity' => 1])
        ->assertRedirect()
        ->assertSessionHasErrors('quantity');

    expect(session('errors')->get('quantity')[0])->toContain('Club Mate')
        ->and(session('errors')->get('quantity')[0])->toContain('Complete or empty your cart first');
});

it('refuses the checkout of a cart the registration form mixed, and places no order', function (): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things['event-a']);
    // Registration places its line without asking (ADR-0087 point 1).
    fulfillmentRulePut($cart, null);
    $account = cartCheckoutAccount();

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer)))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::Mixed)
            ->and($e->getMessage())->toContain('Pickup at the event')
            ->and($e->getMessage())->toContain('Nothing to collect'));

    expect(Order::query()->count())->toBe(0)
        ->and(Cart::query()->sole()->isOpen())->toBeTrue();
});

it('refuses the checkout of goods for two events, which cannot share an order', function (): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things['event-a']);
    // The second event's goods slipped in beside the first's, e.g. a product
    // whose event the organiser changed while it sat in the cart.
    $things['event-a-too']->product->forceFill(['event_id' => $things['event-b']->product->event_id])->save();
    CartLine::factory()->forCart($cart)->create(['ref_id' => $things['event-a-too']->getKey(), 'label' => 'Cola']);
    $account = cartCheckoutAccount();

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer)))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::OtherEvent));

    expect(Order::query()->count())->toBe(0);
});

it('marks a mixed cart on the cart page and says why before the buyer tries', function (): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things['pickup']);
    fulfillmentRulePut($cart, null);

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Show')
            ->where('cart.fulfillment', null)
            ->where('cart.fulfillmentProblem', fn (string $problem): bool => str_contains($problem, 'cannot be in one order')));
});

it('sends the buyer of a mixed cart back to the cart from the checkout endpoint', function (): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things['none']);
    $account = cartCheckoutAccount();
    $this->actingAs($buyer)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');
    fulfillmentRulePut($cart, null);
    $things['none']->product->forceFill(['fulfillment_type' => FulfillmentType::Pickup])->save();

    $this->actingAs($buyer)
        ->post('/cart/checkout', ['account' => $account->id])
        ->assertRedirect('/cart');

    expect(Order::query()->count())->toBe(0);
});

it('writes the one type onto the order', function (string $kind, FulfillmentType $type): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things[$kind]);
    $account = cartCheckoutAccount();

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    expect(Order::query()->sole()->fulfillment_type)->toBe($type);
})->with([
    'goods to collect at the organiser' => ['pickup', FulfillmentType::Pickup],
    'goods with nothing to collect' => ['none', FulfillmentType::None],
    'a ticket' => ['registration', FulfillmentType::None],
]);

it('counts each refusal by reason, and not the cart page saying it first', function (): void {
    [$buyer, $cart, $things] = fulfillmentRuleFixture();
    fulfillmentRulePut($cart, $things['none']);

    try {
        app(AddProductToCart::class)->handle($cart, $things['pickup'], 1);
    } catch (FulfillmentRefusedException) {
        // counted below
    }

    CartLine::factory()->forCart($cart)->create(['ref_id' => $things['pickup']->getKey(), 'label' => 'Hoodie']);
    $this->actingAs($buyer)->get('/cart')->assertOk();

    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect($rendered)->toContain('konventix_fulfillment_refusals_total{brand="'.Brand::query()->whereKey($cart->brand_id)->value('slug').'",reason="mixed"} 1');
});
