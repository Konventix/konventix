<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\ApplyCouponCode;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\PlaceRegistrationLineInCart;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\RegistrationLinePlacedInCart;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Commerce\Orders\AbandonedCheckouts;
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
    $order = Order::factory()->forPayer((string) $user->getKey())->settles('registration', $registrationId)->forRequest((string) Str::ulid())->cancelled()->create();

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

it('puts the code back when Pay now follows an abandoned checkout (D-CHK-01)', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $code = payAgainCouponsCode('LEFT10', $typeId, owner: (string) $user->getKey());
    $abandoned = payAgainCouponsExpired($brand, $user, [$code], reason: AbandonedCheckouts::REASON);
    Order::withoutBrandScope()->where('payer_user_id', $user->getKey())->update([
        'status' => OrderStatus::Abandoned->value,
        'abandoned_at' => now(),
    ]);

    payAgainCouponsPlace($brand, $user, $abandoned['registrationId'], $typeId);

    $cart = Cart::withoutBrandScope()->where('payer_user_id', $user->getKey())->sole();

    expect(CartCouponCode::withoutBrandScope()->where('cart_id', $cart->getKey())->count())->toBe(1)
        ->and(app(CartPricing::class)->price($cart)->appliedCodes)->toHaveCount(1);
});

it('puts the code back when the organiser cancelled the unpaid order', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $code = payAgainCouponsCode('ORGA10', $typeId, owner: (string) $user->getKey());
    $cancelled = payAgainCouponsExpired($brand, $user, [$code], reason: CancelUnpaidOrder::REASON_CANCELLED_UNPAID);

    payAgainCouponsPlace($brand, $user, $cancelled['registrationId'], $typeId);

    $cart = Cart::withoutBrandScope()->where('payer_user_id', $user->getKey())->sole();

    expect(CartCouponCode::withoutBrandScope()->where('cart_id', $cart->getKey())->count())->toBe(1);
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

it('still places the line and announces it when putting a code back fails', function (): void {
    Event::fake([RegistrationLinePlacedInCart::class]);
    Exceptions::fake();

    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $code = payAgainCouponsCode('BOOM', $typeId);
    $expired = payAgainCouponsExpired($brand, $user, [$code]);

    // The cart ran out between the placement and the re-application, say.
    app()->bind(ApplyCouponCode::class, fn () => new class
    {
        public function authorize(): bool
        {
            return true;
        }

        public function handle(): never
        {
            throw new LogicException('Codes are applied to an open cart only.');
        }
    });

    payAgainCouponsPlace($brand, $user, $expired['registrationId'], $typeId);

    expect(CartLine::withoutBrandScope()->where('ref_id', $expired['registrationId'])->count())->toBe(1);
    Exceptions::assertReported(LogicException::class);
    Event::assertDispatched(RegistrationLinePlacedInCart::class, fn ($event) => $event->registrationId === $expired['registrationId']);
});

it('only brings back the codes that discounted this registration when the lapsed order settled several', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $mine = payAgainCouponsCode('MINE', $typeId);
    $theirs = payAgainCouponsCode('THEIRS', $typeId);
    $registrationId = (string) Str::ulid();
    $otherRegistrationId = (string) Str::ulid();

    $order = Order::factory()->forPayer((string) $user->getKey())->settles('cart', (string) Str::ulid())->cancelled()->create();

    foreach ([[$registrationId, $mine], [$otherRegistrationId, $theirs]] as $position => [$settledId, $code]) {
        $line = OrderLine::factory()->forOrder($order)->create([
            'position' => $position + 1,
            'settles_kind' => CartLineKind::Registration->value,
            'settles_ref' => $settledId,
        ]);
        $redemption = CouponRedemption::factory()->forCode($code)->forPayer((string) $user->getKey())->create([
            'state' => CouponRedemptionState::Released,
            'order_id' => $order->getKey(),
            'released_reason' => 'payment_window_expired',
            'released_at' => now(),
        ]);
        OrderLineDiscount::factory()->create(['order_line_id' => $line->getKey(), 'coupon_redemption_id' => $redemption->getKey()]);
    }

    payAgainCouponsPlace($brand, $user, $registrationId, $typeId);

    $cart = Cart::withoutBrandScope()->where('payer_user_id', $user->getKey())->sole();
    $onCart = CartCouponCode::withoutBrandScope()->where('cart_id', $cart->getKey())->pluck('coupon_code_id')->all();

    expect($onCart)->toBe([$mine->getKey()]);
});

it('uses the codes of the latest expired order when the registration expired twice', function (): void {
    $brand = payAgainCouponsBrand($this->withBrand());
    $user = User::factory()->create();
    $typeId = (string) Str::ulid();
    $old = payAgainCouponsCode('FIRST', $typeId);
    $new = payAgainCouponsCode('SECOND', $typeId);
    $registrationId = (string) Str::ulid();

    foreach ([[$old, now()->subDay()], [$new, now()]] as [$code, $at]) {
        $order = Order::factory()->forPayer((string) $user->getKey())->settles('registration', $registrationId)->forRequest((string) Str::ulid())->cancelled()->create();
        $order->forceFill(['updated_at' => $at])->saveQuietly();
        CouponRedemption::factory()->forCode($code)->forPayer((string) $user->getKey())->create([
            'state' => CouponRedemptionState::Released,
            'order_id' => $order->getKey(),
            'released_reason' => 'payment_window_expired',
            'released_at' => $at,
        ]);
    }

    payAgainCouponsPlace($brand, $user, $registrationId, $typeId);

    $cart = Cart::withoutBrandScope()->where('payer_user_id', $user->getKey())->sole();

    expect(CartCouponCode::withoutBrandScope()->where('cart_id', $cart->getKey())->pluck('coupon_code_id')->all())
        ->toBe([$new->getKey()]);
});
