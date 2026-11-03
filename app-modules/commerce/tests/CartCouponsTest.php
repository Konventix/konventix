<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ApplyCouponCode;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\RemoveCouponCode;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * Codes on the cart (ADR-0079, spec §6, §11, §12): apply and remove
 * through the dispatcher, re-validation on every render, the list-price
 * subtotal with one row per code, "Available for you", the €0 flag, the
 * confirm step's summary and the `coupon-apply` throttle.
 *
 * The cart: 2 × 10.00 net shirt (23.80 gross, position 0) and one 50.00
 * net weekend ticket (59.50 gross, position 1) — subtotal 83.30 gross,
 * 70.00 net, 13.30 tax. Every cart line is gross-displayed (R8).
 *
 * Helper names prefixed `cartCoupons*` (.ai/rules/tests.md).
 */
function cartCouponsBrand(Brand $brand): Brand
{
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

/**
 * @return array{cart: Cart, eventId: string, typeId: string, variant: ProductVariant, shirtLineId: string, ticketLineId: string}
 */
function cartCouponsCart(Brand $brand, User $payer): array
{
    $eventId = (string) Str::ulid();
    $typeId = (string) Str::ulid();
    $product = Product::factory()->published()->create(['unit_amount_net' => '10.00']);
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(10)->create();
    $cart = app(OpenCart::class)->handle((string) $brand->getKey(), (string) $payer->getKey());
    $shirt = app(AddProductToCart::class)->handle($cart, $variant, 2);

    // The shape `PlaceRegistrationLineInCart` writes: the settlement
    // request's own binding context (RequestSettlement).
    $registrationId = (string) Str::ulid();
    $ticket = CartLine::factory()->forCart($cart)->registration($registrationId)->create([
        'ref_id' => $registrationId,
        'label' => 'Weekend Ticket',
        'unit_amount_net' => '50.00',
        'position' => 1,
        'binding_context' => [
            'event_id' => $eventId,
            'registration_type_ids' => [$typeId],
            'entry_condition_ids' => [],
            'registration_id' => $registrationId,
        ],
    ]);

    return [
        'cart' => $cart->fresh(),
        'eventId' => $eventId,
        'typeId' => $typeId,
        'variant' => $variant,
        'shirtLineId' => (string) $shirt->getKey(),
        'ticketLineId' => (string) $ticket->getKey(),
    ];
}

/**
 * @param  list<array{0: CouponTargetKind, 1: string}>  $targets
 */
function cartCouponsCode(string $code, CouponKind $kind, string $value, array $targets = [], array $coupon = [], ?string $owner = null): CouponCode
{
    $model = Coupon::factory()->kind($kind, $value)->create(['name' => 'Weekend deal', ...$coupon]);

    foreach ($targets as [$targetKind, $targetId]) {
        CouponTarget::factory()->forCoupon($model)->create(['kind' => $targetKind, 'target_id' => $targetId]);
    }

    $factory = CouponCode::factory()->forCoupon($model);

    return ($owner === null ? $factory : $factory->personal($owner))->create(['code' => $code]);
}

it('applies a code and shows the list subtotal, one row per code and the discounted total', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    ['cart' => $cart, 'typeId' => $typeId] = cartCouponsCart($brand, $user);
    cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00', [[CouponTargetKind::RegistrationType, $typeId]]);

    $this->actingAs($user)->post('/cart/coupons', ['code' => ' weekend '])->assertSessionHasNoErrors()->assertRedirect();

    // 10 % of the ticket's 50.00 net = 5.00 → 45.00 + 8.55 = 53.55 (59.50 − 5.95).
    // The shirt keeps 23.80. Total 77.35 gross, 65.00 net, 12.35 tax.
    $this->actingAs($user)
        ->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Show')
            ->where('cart.subtotalGross', '83.30')
            ->where('cart.totalNet', '65.00')
            ->where('cart.totalTax', '12.35')
            ->where('cart.totalGross', '77.35')
            ->where('cart.lines.1.lineGross', '59.50')
            ->has('cart.coupons', 1)
            ->where('cart.coupons.0.code', 'WEEKEND')
            ->where('cart.coupons.0.name', 'Weekend deal')
            ->where('cart.coupons.0.discountGross', '5.95')
            ->where('cart.droppedCoupons', [])
            ->where('cart.acceptsCodes', true)
            ->where('cart.zeroTotal', false));

    expect(CartCouponCode::query()->where('cart_id', $cart->id)->sole()->position)->toBe(1);
});

it('reads a registration line\'s event from its binding context and a product line\'s from its product', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    ['cart' => $cart, 'eventId' => $eventId, 'variant' => $variant, 'shirtLineId' => $shirtLineId, 'ticketLineId' => $ticketLineId] = cartCouponsCart($brand, $user);
    $code = cartCouponsCode('EVENT5', CouponKind::AmountPerOrder, '5.00', [[CouponTargetKind::Event, $eventId]]);
    CartCouponCode::factory()->create(['cart_id' => $cart->id, 'coupon_code_id' => $code->id, 'position' => 1]);

    // €5 per order, eligible: the ticket only — the shirt's product has no event.
    // 5.00 × 100 / 119 = 4.2016 → 4.20 net; 45.80 + 8.702→8.70 = 54.50 (59.50 − 5.00); total 78.30.
    $priced = app(CartPricing::class)->price($cart);

    expect($priced->pricing->discountNetFor($ticketLineId))->toBe('4.20')
        ->and($priced->pricing->discountNetFor($shirtLineId))->toBe('0.00')
        ->and($priced->calculation->totalGross)->toBe('78.30')
        ->and($priced->subtotalGross)->toBe('83.30')
        ->and($priced->discountGrossForCoupon($code->coupon_id))->toBe('5.00')
        ->and($priced->listLineGross[$ticketLineId])->toBe('59.50');

    // The product joins the event: both lines are eligible and the €5 splits
    // 23.80 : 59.50 of 83.30 — 500 ct × 23.8 / 83.3 = 142.8571 → 143 (largest
    // remainder), 500 × 59.5 / 83.3 = 357.1428 → 357. Shirt 1.43 × 100 / 119 =
    // 1.2016 → 1.20 net (22.37 gross); ticket 3.57 × 100 / 119 = 3.0000 → 3.00
    // net (55.93 gross); total still 78.30.
    $variant->product->forceFill(['event_id' => $eventId])->save();

    $both = app(CartPricing::class)->price($cart);

    expect($both->pricing->discountNetFor($shirtLineId))->toBe('1.20')
        ->and($both->pricing->discountNetFor($ticketLineId))->toBe('3.00')
        ->and($both->discountGrossFor($code->coupon_id, $shirtLineId))->toBe('1.43')
        ->and($both->discountGrossFor($code->coupon_id, $ticketLineId))->toBe('3.57')
        ->and($both->calculation->totalGross)->toBe('78.30');
});

it('refuses an unknown code, and somebody else\'s personal code, on the field and stores nothing', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);
    cartCouponsCode('THEIRS', CouponKind::Percent, '15.00', owner: (string) User::factory()->create()->getKey());

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'NOPE'])->assertSessionHasErrors(['code' => 'This code is not valid.']);
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'THEIRS'])->assertSessionHasErrors(['code' => 'This code is not valid.']);

    expect(CartCouponCode::query()->count())->toBe(0);
});

it('keeps one row when the same code is applied twice, and removes it again', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    ['cart' => $cart] = cartCouponsCart($brand, $user);
    $code = cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00');

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'WEEKEND'])->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'weekend'])->assertSessionHasNoErrors();

    expect(CartCouponCode::query()->where('cart_id', $cart->id)->count())->toBe(1);

    $this->actingAs($user)->delete('/cart/coupons/'.$code->id)->assertRedirect();

    expect(CartCouponCode::query()->where('cart_id', $cart->id)->exists())->toBeFalse();
});

it('removes only codes on the remover\'s own cart', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $owner = User::factory()->create();
    $other = User::factory()->create();
    ['cart' => $cart] = cartCouponsCart($brand, $owner);
    cartCouponsCart($brand, $other);
    $code = cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00');
    CartCouponCode::factory()->create(['cart_id' => $cart->id, 'coupon_code_id' => $code->id]);

    $this->actingAs($other)->delete('/cart/coupons/'.$code->id)->assertRedirect();

    expect(CartCouponCode::query()->where('cart_id', $cart->id)->exists())->toBeTrue();
});

it('keeps the reason for a dropped code through an Inertia prefetch until a real page view (#443)', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);
    $code = cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00');
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'WEEKEND'])->assertSessionHasNoErrors();
    $code->coupon->forceFill(['disabled_at' => now()])->save();

    // The prefetch response is cached client-side and shown on the click:
    // it carries no notice, so the first real render shows it exactly once.
    $this->actingAs($user)
        ->get('/cart', ['Purpose' => 'prefetch'])
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.droppedCoupons', []));

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.droppedCoupons.0.code', 'WEEKEND')
            ->where('cart.droppedCoupons.0.reason', 'This code has been switched off.'));

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.droppedCoupons', []));
});

it('drops a code that went invalid on the next render and says why', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    ['cart' => $cart] = cartCouponsCart($brand, $user);
    $code = cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00');
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'WEEKEND'])->assertSessionHasNoErrors();

    $code->coupon->forceFill(['disabled_at' => now()])->save();

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.coupons', [])
            ->where('cart.droppedCoupons.0.code', 'WEEKEND')
            ->where('cart.droppedCoupons.0.reason', 'This code has been switched off.')
            ->where('cart.totalGross', '83.30'));

    expect(CartCouponCode::query()->where('cart_id', $cart->id)->exists())->toBeFalse();
});

it('offers the person\'s personal codes and stops offering one once it is applied', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);
    $personal = cartCouponsCode('SUMMER-AB12', CouponKind::Percent, '15.00', coupon: ['name' => 'Summer guests', 'ends_at' => now()->addMonth()], owner: (string) $user->getKey());

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.availableCoupons', 1)
            ->where('cart.availableCoupons.0.code', 'SUMMER-AB12')
            ->where('cart.availableCoupons.0.name', 'Summer guests')
            ->where('cart.availableCoupons.0.summary', '15 % off')
            ->where('cart.availableCoupons.0.validUntil', $personal->coupon->ends_at?->toIso8601String())
            // No shared code in the brand, but a personal one on offer.
            ->where('cart.acceptsCodes', true));

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'SUMMER-AB12'])->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.availableCoupons', [])
            ->where('cart.coupons.0.code', 'SUMMER-AB12'));
});

it('hides the code field from a brand without codes', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);
    cartCouponsCode('ELSEWHERES', CouponKind::Percent, '10.00', owner: (string) User::factory()->create()->getKey());

    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.acceptsCodes', false)
            ->where('cart.availableCoupons', [])
            ->where('cart.coupons', [])
            // Without a coupon the subtotal is the total.
            ->where('cart.subtotalGross', '83.30')
            ->where('cart.totalGross', '83.30'));
});

it('flags a cart a coupon makes free', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);
    cartCouponsCode('FREE', CouponKind::Percent, '100.00');

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'FREE'])->assertSessionHasNoErrors();

    // 100 % of 20.00 and of 50.00 net: both lines 0.00; the code's row is the whole 83.30.
    $this->actingAs($user)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.totalGross', '0.00')
            ->where('cart.coupons.0.discountGross', '83.30')
            ->where('cart.zeroTotal', true)
            ->where('cart.billingAddressRequired', false));
});

it('carries the subtotal and the code rows onto the confirm step', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    ['typeId' => $typeId] = cartCouponsCart($brand, $user);
    cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00', [[CouponTargetKind::RegistrationType, $typeId]]);
    $account = cartCheckoutAccount();

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'WEEKEND'])->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');

    $this->actingAs($user)
        ->get('/cart/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->where('summary.subtotalGross', '83.30')
            ->where('summary.totalGross', '77.35')
            ->where('summary.lines.1.lineGross', '59.50')
            ->where('summary.coupons.0.code', 'WEEKEND')
            ->where('summary.coupons.0.discountGross', '5.95')
            ->where('summary.droppedCoupons', []));
});

it('lets an account try ten codes a minute', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->post('/cart/coupons', ['code' => 'GUESS'.$attempt])->assertSessionHasErrors('code');
    }

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'GUESS11'])->assertStatus(429);
});

it('does not let one address\'s accounts crowd each other out of the throttle', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $first = User::factory()->create();
    $second = User::factory()->create();
    cartCouponsCart($brand, $first);
    cartCouponsCart($brand, $second);

    foreach ([$first, $second] as $user) {
        foreach (range(1, 10) as $attempt) {
            $this->actingAs($user)->post('/cart/coupons', ['code' => 'GUESS'.$attempt])->assertSessionHasErrors('code');
        }
    }

    $this->actingAs($first)->post('/cart/coupons', ['code' => 'GUESS11'])->assertStatus(429);
});

it('lets only the cart\'s payer apply or remove a code', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    ['cart' => $cart] = cartCouponsCart($brand, User::factory()->create());

    commerceAssertDenied(ApplyCouponCode::class, $cart, 'WEEKEND');
    commerceAssertDenied(RemoveCouponCode::class, $cart, (string) Str::ulid());
});

it('sums two combinable codes on the cart: a row each, and the total is the subtotal less both (#443)', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    cartCouponsCart($brand, $user);
    cartCouponsCode('TENPERCENT', CouponKind::Percent, '10.00', coupon: ['combinable' => true]);
    cartCouponsCode('FIVEOFF', CouponKind::AmountPerOrder, '5.00', coupon: ['combinable' => true]);

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'FIVEOFF'])->assertSessionHasNoErrors();
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'TENPERCENT'])->assertSessionHasNoErrors();

    // Percent runs before the amount (rule 1): 10 % of 20.00 and 50.00 net leaves 18.00 and
    // 45.00; the €5 splits 21.42 : 53.55 of 74.97 → 1.43 and 3.57 gross. The 10 % rows are
    // (2.00 + 5.00) × 1.19 = 8.33 gross, so 83.30 − 8.33 − 5.00 = 69.97.
    $this->actingAs($user)
        ->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.subtotalGross', '83.30')
            ->has('cart.coupons', 2)
            ->where('cart.coupons.0.code', 'FIVEOFF')
            ->where('cart.coupons.0.discountGross', '5.00')
            ->where('cart.coupons.1.code', 'TENPERCENT')
            ->where('cart.coupons.1.discountGross', '8.33')
            ->where('cart.totalGross', '69.97'));
});

it('answers 404 to applying or removing a code when the person has no open cart (#443)', function (): void {
    $brand = cartCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $code = cartCouponsCode('WEEKEND', CouponKind::Percent, '10.00');

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'WEEKEND'])->assertNotFound();
    $this->actingAs($user)->delete('/cart/coupons/'.$code->id)->assertNotFound();

    expect(CartCouponCode::query()->count())->toBe(0);
});
