<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Actions\ReleaseCouponRedemptions;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Gdpr\CommerceGdprHandler;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * A person's coupons as personal data (#440, coupons spec §12): exported
 * beside their orders, erased where nothing commercial depends on them,
 * moved on an account merge. Helper names prefixed `couponData`
 * (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $coupon
 */
function couponDataCode(string $ownerId, string $code, array $coupon = []): CouponCode
{
    $model = Coupon::factory()->create([
        'name' => 'Winter LAN',
        'kind' => CouponKind::Percent,
        'value' => '15.00',
        'starts_at' => now()->subDay(),
        ...$coupon,
    ]);

    return CouponCode::factory()->create([
        'coupon_id' => $model->getKey(),
        'code' => $code,
        'owner_user_id' => $ownerId,
    ]);
}

/** @param  array<string, mixed>  $attributes */
function couponDataRedemption(CouponCode $code, string $payerId, CouponRedemptionState $state, ?string $orderId = null, array $attributes = []): CouponRedemption
{
    return CouponRedemption::factory()->create([
        'coupon_id' => $code->coupon_id,
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => $payerId,
        'state' => $state,
        'order_id' => $orderId,
        'discount_net' => '4.20',
        'discount_gross' => '5.00',
        'currency' => 'EUR',
        ...$attributes,
    ]);
}

it('exports the subject\'s personal codes and redemptions across the operator\'s brands', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();
    $order = Order::factory()->forPayer($me->getKey())->paid()->create();
    $winter = couponDataCode($me->getKey(), 'WINTER15');
    couponDataRedemption($winter, $me->getKey(), CouponRedemptionState::Spent, $order->getKey(), ['spent_at' => now()]);
    couponDataCode(User::factory()->create()->getKey(), 'THEIRS1');

    $this->withBrand(Brand::factory()->create());
    couponDataCode($me->getKey(), 'SUMMER10', ['name' => 'Summer LAN']);
    $this->withBrand($brand);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($me->getKey()));

    expect(collect($export['coupon_codes'])->pluck('code')->all())->toEqualCanonicalizing(['WINTER15', 'SUMMER10'])
        ->and(collect($export['coupon_codes'])->firstWhere('code', 'SUMMER10')['coupon'])->toBe('Summer LAN')
        ->and($export['coupon_redemptions'])->toHaveCount(1)
        ->and($export['coupon_redemptions'][0])->toMatchArray([
            'coupon' => 'Winter LAN',
            'code' => 'WINTER15',
            'state' => 'spent',
            'order_id' => $order->getKey(),
            'discount_gross' => '5.00',
            'currency' => 'EUR',
        ]);
});

it('exports each order line\'s discount', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $order = Order::factory()->forPayer($me->getKey())->paid()->create();
    OrderLine::factory()->forOrder($order)->create([
        'unit_amount_net' => '30.00',
        'discount_net' => '4.20',
        'line_net' => '25.80',
        'line_tax' => '4.90',
        'line_gross' => '30.70',
    ]);

    $export = (new CommerceGdprHandler)->exportFor(SubjectRef::forUser($me->getKey()));

    expect($export['orders'][0]['lines'][0]['discount_net'])->toBe('4.20');
});

it('deletes unused personal codes and order-less released uses on erasure, keeping what an order or a registration still holds', function (DeletionMode $mode): void {
    $this->withBrand();
    $me = User::factory()->create();
    $order = Order::factory()->forPayer($me->getKey())->paid()->create();

    $unused = couponDataCode($me->getKey(), 'UNUSED1');
    $cart = Cart::factory()->forPayer($me->getKey())->expired()->create();
    CartCouponCode::factory()->create(['cart_id' => $cart->getKey(), 'coupon_code_id' => $unused->getKey(), 'position' => 1]);

    $spent = couponDataCode($me->getKey(), 'SPENT1');
    $spentUse = couponDataRedemption($spent, $me->getKey(), CouponRedemptionState::Spent, $order->getKey(), ['spent_at' => now()]);

    $released = couponDataCode($me->getKey(), 'RELEASED1');
    couponDataRedemption($released, $me->getKey(), CouponRedemptionState::Released, attributes: ['released_at' => now(), 'released_reason' => 'registration_cancelled']);

    $reserved = couponDataCode($me->getKey(), 'RESERVED1');
    $reservedUse = couponDataRedemption($reserved, $me->getKey(), CouponRedemptionState::Reserved, attributes: ['registration_id' => (string) Str::ulid()]);

    couponDataCode(User::factory()->create()->getKey(), 'THEIRS1');

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($me->getKey()), $mode);

    expect(CouponCode::query()->pluck('code')->sort()->values()->all())->toBe(['RESERVED1', 'SPENT1', 'THEIRS1'])
        ->and(CouponRedemption::query()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$spentUse->getKey(), $reservedUse->getKey()])->sort()->values()->all())
        ->and($spentUse->refresh()->payer_user_id)->toBe($me->getKey())
        ->and(CartCouponCode::query()->count())->toBe(0);
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

it('moves personal codes and redemptions to the surviving account, leaving a clashing code on the closed one', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $moved = couponDataCode($closed, 'SUMMER10');
    $clash = couponDataCode($closed, 'CLOSED15');
    CouponCode::factory()->create(['coupon_id' => $clash->coupon_id, 'code' => 'SURVIVOR15', 'owner_user_id' => $survivor]);
    $use = couponDataRedemption($moved, $closed, CouponRedemptionState::Spent, attributes: ['spent_at' => now()]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($moved->refresh()->owner_user_id)->toBe($survivor)
        ->and($clash->refresh()->owner_user_id)->toBe($closed)
        ->and($use->refresh()->payer_user_id)->toBe($survivor)
        ->and(identityMergeLines($report, 'commerce'))->toBe([
            ['module' => 'commerce', 'what' => 'Personal coupon codes', 'count' => 1],
            ['module' => 'commerce', 'what' => 'Coupon redemptions', 'count' => 1],
        ])
        ->and(identityMergeLines($report, 'commerce', 'conflicts'))->toBe([[
            'module' => 'commerce',
            'what' => 'Personal coupon code for the same coupon',
            'resolution' => "The surviving account keeps its own code; the closed account's code stays with the closed account.",
        ]]);
});

it('keeps counting an erased person\'s order-less reservation against the limit until the registration lifecycle releases it (#443)', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $code = couponDataCode($me->getKey(), 'HELD1', ['max_uses' => 1]);
    $use = couponDataRedemption($code, $me->getKey(), CouponRedemptionState::Reserved, attributes: ['registration_id' => $registrationId]);

    (new CommerceGdprHandler)->delete(SubjectRef::forUser($me->getKey()), DeletionMode::Erase);

    // The registration still stands (Registration's erasure scrubs billing fields only),
    // so the use it holds is still taken: a deliberate trade-off, not a leak.
    expect(CouponRedemption::query()->counting()->where('coupon_id', $code->coupon_id)->count())->toBe(1);

    app(ReleaseCouponRedemptions::class)->handle($registrationId, 'registration_cancelled', ReleaseCouponRedemptions::HOLDER_REGISTRATION);

    expect($use->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and(CouponRedemption::query()->counting()->where('coupon_id', $code->coupon_id)->count())->toBe(0);
});
