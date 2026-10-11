<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Coupons\CouponMissLimiter;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Coupons\RegistrationCouponCodes;
use Konventix\Registration\Models\RegistrationType;

/**
 * The short lockout after repeated wrong codes (coupons spec §12, #444):
 * five refused codes in fifteen minutes lock an account's code entry for
 * fifteen minutes, on the cart and on the registration form alike.
 *
 * Helper names prefixed `missLockout*` (.ai/rules/tests.md).
 */
function missLockoutCart(Brand $brand, User $payer): void
{
    $brand->operator()->associate(Operator::factory()->create())->save();
    $variant = ProductVariant::factory()->for(Product::factory()->published()->create(['unit_amount_net' => '10.00']), 'product')->withCapacity(10)->create();
    $cart = app(OpenCart::class)->handle((string) $brand->getKey(), (string) $payer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
}

function missLockoutCode(string $code, ?string $owner = null): CouponCode
{
    $coupon = Coupon::factory()->kind(CouponKind::Percent, '10.00')->create(['name' => 'Deal']);
    $factory = CouponCode::factory()->forCoupon($coupon);

    return ($owner === null ? $factory : $factory->personal($owner))->create(['code' => $code]);
}

function missLockoutMiss(object $test, User $user, string $code = 'NOPE'): void
{
    $test->actingAs($user)->post('/cart/coupons', ['code' => $code])->assertSessionHasErrors('code');
}

beforeEach(function (): void {
    Cache::flush();
});

it('locks the account after five misses and turns even a valid code away', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);
    missLockoutCode('GOOD');

    foreach (range(1, 5) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'GOOD'])
        ->assertSessionHasErrors(['code' => 'Too many invalid codes. Please try again in 15 minutes.']);
    expect(CartCouponCode::query()->count())->toBe(0);
});

it('does not lock after four misses, and a valid code neither counts nor resets', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);
    missLockoutCode('GOOD');

    foreach (range(1, 4) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'GOOD'])->assertSessionHasNoErrors();
    expect(CartCouponCode::query()->count())->toBe(1);

    // The fifth miss is still the fifth: the accepted code reset nothing.
    missLockoutMiss($this, $user, 'NOPE5');
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'OTHER'])
        ->assertSessionHasErrors(['code' => 'Too many invalid codes. Please try again in 15 minutes.']);
});

it('counts a stranger\'s personal code like an unknown one', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);
    missLockoutCode('THEIRS', (string) User::factory()->create()->getKey());

    foreach (range(1, 3) as $i) {
        missLockoutMiss($this, $user, 'THEIRS');
    }
    missLockoutMiss($this, $user, 'NOPE1');
    missLockoutMiss($this, $user, 'NOPE2');

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'THEIRS'])
        ->assertSessionHasErrors(['code' => 'Too many invalid codes. Please try again in 15 minutes.']);
});

it('counts per account and counts down the minutes', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $other = User::factory()->create();
    missLockoutCart($brand, $user);
    missLockoutCart($brand, $other);

    foreach (range(1, 5) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    $this->travel(5 * 60 + 1)->seconds();
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'X'])
        ->assertSessionHasErrors(['code' => 'Too many invalid codes. Please try again in 10 minutes.']);
    $this->actingAs($other)->post('/cart/coupons', ['code' => 'X'])
        ->assertSessionHasErrors(['code' => 'This code is not valid.']);
});

it('lifts the lock after fifteen minutes and starts counting afresh', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);
    missLockoutCode('GOOD');

    foreach (range(1, 5) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    $this->travel(15 * 60 + 1)->seconds();

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'NOPE6'])
        ->assertSessionHasErrors(['code' => 'This code is not valid.']);
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'GOOD'])->assertSessionHasNoErrors();
    expect(CartCouponCode::query()->count())->toBe(1);
});

it('forgets misses older than the window', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);

    foreach (range(1, 4) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    $this->travel(15 * 60 + 1)->seconds();
    missLockoutMiss($this, $user, 'NOPE5');

    $this->actingAs($user)->post('/cart/coupons', ['code' => 'NOPE6'])
        ->assertSessionHasErrors(['code' => 'This code is not valid.']);
});

it('counts every refused code of the registration form and locks the cart too', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $userId = (string) $user->getKey();

    $result = RegistrationCouponCodes::quote($type, $userId, ['A1', 'A2', 'A3'], 1);
    expect($result->refusals)->toHaveCount(3)
        ->and(app(CouponMissLimiter::class)->lockedForSeconds($userId))->toBe(0);

    $result = RegistrationCouponCodes::quote($type, $userId, ['A4', 'A5', 'A6'], 1);
    expect(array_values($result->refusals)[0])->toBe('This code is not valid.')
        ->and(array_values($result->refusals)[2])->toContain('Too many invalid codes')
        ->and(app(CouponMissLimiter::class)->lockedForSeconds($userId))->toBeGreaterThan(0);
});

it('never counts a refusal of a code that exists, however often the form re-prices', function (): void {
    paidInvoiceBrand();
    $user = User::factory()->create();
    $type = RegistrationType::factory()->invoiceSettled()->create();
    $userId = (string) $user->getKey();
    $coupon = Coupon::factory()->kind(CouponKind::Percent, '10.00')->create(['name' => 'Big order', 'min_order_gross' => '99999.00']);
    CouponCode::factory()->forCoupon($coupon)->create(['code' => 'BIGORDER']);

    foreach (range(1, 6) as $i) {
        $result = RegistrationCouponCodes::quote($type, $userId, ['BIGORDER'], $i);
        expect(array_values($result->refusals)[0])->not->toContain('Too many invalid codes')->not->toBe('This code is not valid.');
    }

    expect(app(CouponMissLimiter::class)->lockedForSeconds($userId))->toBe(0);
});

it('does not count a refused code of the cart that exists either', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);
    $coupon = Coupon::factory()->kind(CouponKind::Percent, '10.00')->create(['name' => 'Big order', 'min_order_gross' => '99999.00']);
    CouponCode::factory()->forCoupon($coupon)->create(['code' => 'BIGORDER']);

    foreach (range(1, 6) as $i) {
        missLockoutMiss($this, $user, 'BIGORDER');
    }

    expect(app(CouponMissLimiter::class)->lockedForSeconds((string) $user->getKey()))->toBe(0);
});

it('says one minute in the singular during the last minute', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);

    foreach (range(1, 5) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    $this->travel(14 * 60 + 10)->seconds();
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'X'])
        ->assertSessionHasErrors(['code' => 'Too many invalid codes. Please try again in 1 minute.']);
});

it('locks on a cache store that hands numbers back as strings, like phpredis', function (): void {
    Cache::extend('stringy', fn () => Cache::repository(new class extends ArrayStore
    {
        public function get($key)
        {
            $value = parent::get($key);

            return is_int($value) ? (string) $value : $value;
        }
    }));
    config(['cache.stores.stringy' => ['driver' => 'stringy'], 'cache.default' => 'stringy']);
    app()->forgetInstance(RateLimiter::class);
    RateLimiter::clearResolvedInstance(RateLimiter::class);

    $limiter = app(CouponMissLimiter::class);

    foreach (range(1, 5) as $i) {
        $limiter->miss('user-1');
    }

    expect($limiter->lockedForSeconds('user-1'))->toBeGreaterThan(0)->toBeLessThanOrEqual(900);
});

it('locks a buyer out through the cart route whatever the request body claims', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    missLockoutCart($brand, $user);
    missLockoutCode('GOOD');

    foreach (range(1, 5) as $i) {
        missLockoutMiss($this, $user, 'NOPE'.$i);
    }

    // The re-application flag is a system caller's argument: no request
    // field reaches it (#441).
    $this->actingAs($user)->post('/cart/coupons', ['code' => 'GOOD', 'reapplication' => true, 'reapply' => 1])
        ->assertSessionHasErrors(['code' => 'Too many invalid codes. Please try again in 15 minutes.']);
    expect(CartCouponCode::query()->count())->toBe(0);
});
