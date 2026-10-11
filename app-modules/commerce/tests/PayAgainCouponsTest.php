<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\PlaceRegistrationLineInCart;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #441: "Pay now" after an expired hosted checkout (ADR-0081) puts the codes
 * back that the expiry released (R9) — through `ApplyCouponCode`'s normal
 * validation, with a dead code reported as dropped with its reason.
 *
 * Helper names prefixed `payAgainCoupons`.
 */
function payAgainCouponsBrand(Brand $brand): Brand
{
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

/**
 * A registration whose order was cancelled `payment_window_expired`, with the
 * redemptions of $codes released by it.
 *
 * @param  list<CouponCode>  $codes
 * @return array{registrationId: string, typeId: string}
 */
function payAgainCouponsExpired(Brand $brand, User $user, array $codes, string $reason = 'payment_window_expired'): array
{
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->forPayer((string) $user->getKey())->settles('registration', $registrationId)->cancelled()->create();

    foreach ($codes as $code) {
        CouponRedemption::factory()->forCode($code)->forPayer((string) $user->getKey())->create([
            'state' => CouponRedemptionState::Released,
            'order_id' => $order->getKey(),
            'released_reason' => $reason,
            'released_at' => now(),
        ]);
    }

    return ['registrationId' => $registrationId, 'typeId' => (string) Str::ulid()];
}

function payAgainCouponsCode(string $code, string $typeId, array $coupon = [], ?string $owner = null): CouponCode
{
    $model = Coupon::factory()->kind(CouponKind::Percent, '10.00')->create(['name' => 'Pay deal', ...$coupon]);
    CouponTarget::factory()->forCoupon($model)->create(['kind' => CouponTargetKind::RegistrationType, 'target_id' => $typeId]);
    $factory = CouponCode::factory()->forCoupon($model);

    return ($owner === null ? $factory : $factory->personal($owner))->create(['code' => $code]);
}

function payAgainCouponsPlace(Brand $brand, User $user, string $registrationId, string $typeId): void
{
    app(PlaceRegistrationLineInCart::class)->handle(
        (string) $brand->getKey(),
        (string) $user->getKey(),
        $registrationId,
        (string) Str::ulid(),
        [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '50.00', 'tax_class' => 'standard']],
        bindingContext: [
            'event_id' => (string) Str::ulid(),
            'registration_type_ids' => [$typeId],
            'entry_condition_ids' => [],
            'registration_id' => $registrationId,
        ],
        payAgain: true,
    );
}

it('puts the code back on the cart when Pay now follows an expired checkout', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $code = payAgainCouponsCode('BACK10', $typeId, owner: (string) $user->getKey());
    $expired = payAgainCouponsExpired($brand, $user, [$code]);

    payAgainCouponsPlace($brand, $user, $expired['registrationId'], $typeId);

    $cart = Cart::withoutBrandScope()->where('payer_user_id', $user->getKey())->sole();
    $priced = app(CartPricing::class)->price($cart);

    // 59.50 gross list, 10 % of 50.00 net = 5.00 net = 5.95 gross off.
    expect(CartCouponCode::withoutBrandScope()->where('cart_id', $cart->getKey())->count())->toBe(1)
        ->and($priced->appliedCodes)->toHaveCount(1)
        ->and($priced->calculation->totalGross)->toBe('53.55');

    // A personal code is shown applied, not also under "Available for you".
    $this->actingAs($user)->get('/cart')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('cart.coupons', 1)
        ->where('cart.coupons.0.code', 'BACK10')
        ->where('cart.availableCoupons', [])
        ->where('cart.droppedCoupons', []));
});

it('leaves the code alone when the order was cancelled for another reason', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $code = payAgainCouponsCode('KEEPOUT', $typeId);
    $expired = payAgainCouponsExpired($brand, $user, [$code], reason: 'registration_cancelled');

    payAgainCouponsPlace($brand, $user, $expired['registrationId'], $typeId);

    expect(CartCouponCode::withoutBrandScope()->count())->toBe(0);
});

it('shows an expired and a used-up code as dropped with their reasons', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $fine = payAgainCouponsCode('FINE', $typeId);
    $old = payAgainCouponsCode('OLD', $typeId, ['ends_at' => now()->subHour()]);
    $full = payAgainCouponsCode('FULL', $typeId, ['max_uses' => 1]);
    CouponRedemption::factory()->forCode($full)->forPayer((string) User::factory()->create()->getKey())->create([
        'state' => CouponRedemptionState::Spent,
        'spent_at' => now(),
    ]);
    $expired = payAgainCouponsExpired($brand, $user, [$fine, $old, $full]);

    payAgainCouponsPlace($brand, $user, $expired['registrationId'], $typeId);

    $this->actingAs($user)->get('/cart')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('cart.coupons', 1)
        ->where('cart.coupons.0.code', 'FINE')
        ->has('cart.droppedCoupons', 2)
        ->where('cart.droppedCoupons.0.code', 'OLD')
        ->where('cart.droppedCoupons.0.reason', CouponRefusal::Expired->message())
        ->where('cart.droppedCoupons.1.code', 'FULL')
        ->where('cart.droppedCoupons.1.reason', CouponRefusal::Exhausted->message()));

    // Shown once, and the dead rows are gone from the cart.
    $this->actingAs($user)->get('/cart')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('cart.droppedCoupons', [])
        ->has('cart.coupons', 1));
});
