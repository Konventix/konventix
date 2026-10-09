<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CouponAudienceRule;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0079 / spec §4: the coupon tables, their models and the two default-0
 * columns on order and credit-note lines. Helper names prefixed
 * `couponModel*` — Pest helpers are process-global (.ai/rules/tests.md).
 */
function couponModelCoupon(array $attributes = []): Coupon
{
    return Coupon::factory()->create($attributes);
}

it('stores a coupon with its targets, audiences, codes and redemptions in the brand', function (): void {
    $brand = $this->withBrand();
    $coupon = couponModelCoupon(['name' => 'Early bird', 'kind' => CouponKind::Percent, 'value' => '15.00', 'combinable' => true]);
    $eventId = (string) Str::ulid();

    CouponTarget::factory()->forCoupon($coupon)->create(['kind' => CouponTargetKind::Event, 'target_id' => $eventId]);
    CouponAudience::factory()->forCoupon($coupon)->create(['rule' => CouponAudienceRule::EventAttended, 'event_id' => $eventId]);
    $code = CouponCode::factory()->forCoupon($coupon)->create(['code' => 'EARLY']);
    $redemption = CouponRedemption::factory()->forCode($code)->create();
    $discount = OrderLineDiscount::factory()->create(['coupon_redemption_id' => $redemption->id, 'discount_net' => '4.20', 'discount_gross' => '5.00']);
    $applied = CartCouponCode::factory()->create(['coupon_code_id' => $code->id, 'position' => 1]);

    $fresh = Coupon::query()->with(['targets', 'audiences', 'codes', 'redemptions'])->findOrFail($coupon->id);

    expect($fresh->brand_id)->toBe($brand->getKey())
        ->and($fresh->kind)->toBe(CouponKind::Percent)
        ->and($fresh->value)->toBe('15.00')
        ->and($fresh->combinable)->toBeTrue()
        ->and($fresh->targets->sole()->kind)->toBe(CouponTargetKind::Event)
        ->and($fresh->targets->sole()->target_id)->toBe($eventId)
        ->and($fresh->audiences->sole()->rule)->toBe(CouponAudienceRule::EventAttended)
        ->and($fresh->codes->sole()->code)->toBe('EARLY')
        ->and($fresh->redemptions->sole()->state)->toBe(CouponRedemptionState::Reserved)
        ->and($redemption->couponCode->id)->toBe($code->id)
        ->and($discount->redemption->id)->toBe($redemption->id)
        ->and($discount->orderLine)->toBeInstanceOf(OrderLine::class)
        ->and($applied->cart)->toBeInstanceOf(Cart::class)
        ->and($applied->couponCode->coupon->id)->toBe($coupon->id);
});

it('normalises a code to one spelling, on its own and when stored', function (string $typed, string $stored): void {
    $this->withBrand();

    expect(CouponCode::normalize($typed))->toBe($stored)
        ->and(CouponCode::factory()->forCoupon(couponModelCoupon())->create(['code' => $typed])->code)->toBe($stored);
})->with([
    'lower case' => ['sommer24', 'SOMMER24'],
    'outer blanks' => ['  Sommer24  ', 'SOMMER24'],
    'inner blanks' => ["som mer\t24", 'SOMMER24'],
    'umlaut' => ['grün', 'GRÜN'],
]);

it('tells a personal code from a shared one', function (): void {
    $this->withBrand();
    $coupon = couponModelCoupon();

    expect(CouponCode::factory()->forCoupon($coupon)->create()->isPersonal())->toBeFalse()
        ->and(CouponCode::factory()->forCoupon($coupon)->personal((string) Str::ulid())->create()->isPersonal())->toBeTrue();
});

it('answers whether a coupon is usable at a moment, as a model and as a query', function (array $attributes, bool $usable): void {
    $this->withBrand();
    Carbon::setTestNow('2026-10-09 12:00:00');
    $coupon = couponModelCoupon($attributes);

    expect($coupon->isUsableAt(now()))->toBe($usable)
        ->and(Coupon::query()->usableAt(now())->whereKey($coupon->id)->exists())->toBe($usable);
})->with([
    'running, open-ended' => [['starts_at' => '2026-10-01 00:00:00', 'ends_at' => null], true],
    'running, ends later' => [['starts_at' => '2026-10-01 00:00:00', 'ends_at' => '2026-10-10 00:00:00'], true],
    'starts exactly now' => [['starts_at' => '2026-10-09 12:00:00'], true],
    'not started yet' => [['starts_at' => '2026-10-09 12:00:01'], false],
    'ended exactly now' => [['starts_at' => '2026-10-01 00:00:00', 'ends_at' => '2026-10-09 12:00:00'], false],
    'switched off' => [['starts_at' => '2026-10-01 00:00:00', 'disabled_at' => '2026-10-02 00:00:00'], false],
    'archived' => [['starts_at' => '2026-10-01 00:00:00', 'archived_at' => '2026-10-02 00:00:00'], false],
]);

it('counts reserved and spent redemptions, never released ones', function (): void {
    $this->withBrand();
    $code = CouponCode::factory()->forCoupon(couponModelCoupon())->create();

    CouponRedemption::factory()->forCode($code)->create(['state' => CouponRedemptionState::Reserved]);
    CouponRedemption::factory()->forCode($code)->create(['state' => CouponRedemptionState::Spent, 'spent_at' => now()]);
    CouponRedemption::factory()->forCode($code)->create(['state' => CouponRedemptionState::Released, 'released_at' => now(), 'released_reason' => 'payment_window_expired']);

    expect(CouponRedemption::query()->where('coupon_code_id', $code->id)->counting()->count())->toBe(2);
});

it('gives order lines and credit-note lines a zero discount by default', function (): void {
    $this->withBrand();

    $orderLine = OrderLine::factory()->create();
    $creditNoteLine = CreditNoteLine::factory()->create();

    // Read before and after a round trip: strict models refuse an attribute
    // the create never set, which is what `$attributes` guards against.
    expect($orderLine->discount_net)->toBe('0.00')
        ->and($orderLine->fresh()->discount_net)->toBe('0.00')
        ->and($creditNoteLine->discount_net)->toBe('0.00')
        ->and($creditNoteLine->fresh()->discount_net)->toBe('0.00');

    $orderLine->forceFill(['discount_net' => '12.34'])->save();

    expect($orderLine->fresh()->discount_net)->toBe('12.34');
});

it('allows a code once per brand, and the same code in another brand', function (): void {
    $this->withBrand();
    $other = Brand::factory()->create();
    $otherCoupon = Coupon::factory()->create(['brand_id' => $other->id]);

    CouponCode::factory()->forCoupon(couponModelCoupon())->create(['code' => 'SOMMER']);
    CouponCode::factory()->forCoupon($otherCoupon)->create(['code' => 'SOMMER']);

    // Last: a violation aborts the surrounding Postgres transaction
    // (.ai/rules/tests.md), so nothing may query after it.
    expect(fn () => CouponCode::factory()->forCoupon(couponModelCoupon())->create(['code' => 'sommer']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('gives one account one personal code per coupon', function (): void {
    $this->withBrand();
    $coupon = couponModelCoupon();
    $owner = (string) Str::ulid();

    CouponCode::factory()->forCoupon($coupon)->personal($owner)->create();
    CouponCode::factory()->forCoupon(couponModelCoupon())->personal($owner)->create();
    CouponCode::factory()->forCoupon($coupon)->count(2)->create();

    expect(fn () => CouponCode::factory()->forCoupon($coupon)->personal($owner)->create())
        ->toThrow(UniqueConstraintViolationException::class);
});
