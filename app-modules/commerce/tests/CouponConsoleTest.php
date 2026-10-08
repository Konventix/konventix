<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Targets\ProductTargetProvider;
use Konventix\Event\Models\Event;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * The coupon console (coupons spec §9, #440): one permission,
 * `commerce.manage-coupons`, covers the list, the editor and every switch.
 */
const COUPON_CONSOLE = 'http://admin.commerce.test/admin';

function couponConsoleAdmin(array $permissions = ['platform.access-admin', 'commerce.manage-coupons']): array
{
    [$operator, $admin] = commerceOperator($permissions);
    $brand = Brand::factory()->for($operator)->create(['slug' => 'cpn-'.strtolower(Str::random(6))]);

    return [$operator, $admin, $brand];
}

function couponConsoleCoupon(Brand $brand, array $attributes = []): Coupon
{
    return Coupon::factory()->create(array_merge([
        'brand_id' => $brand->getKey(),
        'name' => 'Early bird',
        'kind' => CouponKind::Percent,
        'value' => '15.00',
        'combinable' => true,
        'starts_at' => now()->subDay(),
        'ends_at' => null,
        'disabled_at' => null,
        'archived_at' => null,
    ], $attributes));
}

/** @return array<string, mixed> */
function couponConsolePayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Winter LAN early bird',
        'kind' => 'percent',
        'value' => '15.00',
        'combinable' => true,
        'startsAt' => now()->toIso8601String(),
        'endsAt' => null,
        'minOrderGross' => null,
        'maxUses' => 100,
        'maxUsesPerPerson' => 1,
        'maxUnitsPerOrder' => null,
        'targets' => [],
        'audiences' => [],
    ], $overrides);
}

it('lists the brand\'s coupons with uses and status, and leaves archived ones out until asked', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $live = couponConsoleCoupon($brand, ['name' => 'Live one', 'max_uses' => 10]);
    $code = CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $live->getKey(), 'code' => 'LIVE0001', 'owner_user_id' => null]);
    CouponRedemption::factory()->create([
        'brand_id' => $brand->getKey(),
        'coupon_id' => $live->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Spent,
        'discount_net' => '5.00',
        'discount_gross' => '5.95',
        'currency' => 'EUR',
    ]);
    couponConsoleCoupon($brand, ['name' => 'Gone', 'archived_at' => now()]);
    couponConsoleCoupon($brand, ['name' => 'Later', 'starts_at' => now()->addWeek()]);

    $this->actingAs($admin)
        ->get(COUPON_CONSOLE.'/coupons?brand='.$brand->getKey().'&sort=name')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/coupons/Index')
            ->has('coupons.data', 2)
            ->where('coupons.data.0.name', 'Later')
            ->where('coupons.data.0.status', 'scheduled')
            ->where('coupons.data.1.name', 'Live one')
            ->where('coupons.data.1.status', 'active')
            ->where('coupons.data.1.uses', 1)
            ->where('coupons.data.1.maxUses', 10)
            ->where('coupons.data.1.discountGrossSpent', '5.95'));

    $this->actingAs($admin)
        ->get(COUPON_CONSOLE.'/coupons?brand='.$brand->getKey().'&status=archived')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('coupons.data', 1)
            ->where('coupons.data.0.name', 'Gone'));
});

it('creates a coupon with targets and an audience for the selected brand', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $event = Event::factory()->create(['brand_id' => $brand->getKey(), 'name' => 'Winter LAN 2027']);
    $summer = Event::factory()->create(['brand_id' => $brand->getKey(), 'name' => 'Summer LAN 2026']);
    $product = productOf($brand, ['name' => 'Con Shirt', 'slug' => 'con-shirt']);

    $this->actingAs($admin)->put(COUPON_CONSOLE.'/selection', ['brandId' => $brand->getKey(), 'eventId' => null])->assertRedirect();

    $this->actingAs($admin)
        ->post(COUPON_CONSOLE.'/coupons', couponConsolePayload([
            'targets' => [
                ['kind' => 'event', 'targetId' => $event->getKey()],
                ['kind' => 'product', 'targetId' => $product->getKey()],
            ],
            'audiences' => [['rule' => 'event_attended', 'eventId' => $summer->getKey()]],
        ]))
        ->assertRedirect();

    $coupon = Coupon::withoutBrandScope()->where('brand_id', $brand->getKey())->sole();

    expect($coupon->name)->toBe('Winter LAN early bird')
        ->and($coupon->kind)->toBe(CouponKind::Percent)
        ->and($coupon->value)->toBe('15.00')
        ->and($coupon->max_uses)->toBe(100)
        ->and(CouponTarget::withoutBrandScope()->where('coupon_id', $coupon->getKey())->orderBy('kind')->pluck('kind')->map->value->all())->toBe(['event', 'product'])
        ->and(CouponAudience::withoutBrandScope()->where('coupon_id', $coupon->getKey())->sole()->event_id)->toBe($summer->getKey());
});

it('refuses to create a coupon when no brand is selected', function (): void {
    [, $admin] = couponConsoleAdmin();

    $this->actingAs($admin)
        ->post(COUPON_CONSOLE.'/coupons', couponConsolePayload())
        ->assertSessionHasErrors('brand');
});

it('refuses a value or a limit the kind cannot carry', function (array $overrides, string $field): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $this->actingAs($admin)->put(COUPON_CONSOLE.'/selection', ['brandId' => $brand->getKey(), 'eventId' => null]);

    $this->actingAs($admin)
        ->post(COUPON_CONSOLE.'/coupons', couponConsolePayload($overrides))
        ->assertSessionHasErrors($field);
})->with([
    'percent above 100' => [['kind' => 'percent', 'value' => '120.00'], 'value'],
    'zero amount' => [['kind' => 'amount_per_unit', 'value' => '0.00'], 'value'],
    'unit cap on a per-order amount' => [['kind' => 'amount_per_order', 'value' => '5.00', 'maxUnitsPerOrder' => 2], 'maxUnitsPerOrder'],
    'end before start' => [['startsAt' => now()->toIso8601String(), 'endsAt' => now()->subDay()->toIso8601String()], 'endsAt'],
]);

it('refuses a target that belongs to another brand', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $foreign = productOf(Brand::factory()->create(), ['slug' => 'foreign-shirt']);
    $this->actingAs($admin)->put(COUPON_CONSOLE.'/selection', ['brandId' => $brand->getKey(), 'eventId' => null]);

    $this->actingAs($admin)
        ->post(COUPON_CONSOLE.'/coupons', couponConsolePayload(['targets' => [['kind' => 'product', 'targetId' => $foreign->getKey()]]]))
        ->assertSessionHasErrors('targets.0.targetId');
});

it('keeps a target whose thing was deleted, shows it as unknown, and lets it go on save', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $coupon = couponConsoleCoupon($brand);
    $goneId = (string) Str::ulid();
    CouponTarget::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'kind' => 'product', 'target_id' => $goneId]);

    $this->actingAs($admin)
        ->get(COUPON_CONSOLE."/coupons/{$coupon->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/coupons/Edit')
            ->where('coupon.targets.0.targetId', $goneId)
            ->where('coupon.targets.0.label', null));

    // Saving it unchanged keeps it …
    $this->actingAs($admin)
        ->put(COUPON_CONSOLE."/coupons/{$coupon->getKey()}", couponConsolePayload(['targets' => [['kind' => 'product', 'targetId' => $goneId]]]))
        ->assertSessionHasNoErrors();
    expect(CouponTarget::withoutBrandScope()->where('coupon_id', $coupon->getKey())->count())->toBe(1);

    // … and leaving it out removes it.
    $this->actingAs($admin)
        ->put(COUPON_CONSOLE."/coupons/{$coupon->getKey()}", couponConsolePayload(['targets' => []]))
        ->assertSessionHasNoErrors();
    expect(CouponTarget::withoutBrandScope()->where('coupon_id', $coupon->getKey())->count())->toBe(0);
});

it('switches a coupon off and on, and archives it', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $coupon = couponConsoleCoupon($brand);

    $this->actingAs($admin)->post(COUPON_CONSOLE."/coupons/{$coupon->getKey()}/disable")->assertRedirect();
    expect($coupon->fresh()->disabled_at)->not->toBeNull();

    $this->actingAs($admin)->post(COUPON_CONSOLE."/coupons/{$coupon->getKey()}/enable")->assertRedirect();
    expect($coupon->fresh()->disabled_at)->toBeNull();

    $this->actingAs($admin)->post(COUPON_CONSOLE."/coupons/{$coupon->getKey()}/archive")->assertRedirect();
    expect($coupon->fresh()->archived_at)->not->toBeNull()
        ->and($coupon->fresh()->disabled_at)->not->toBeNull();
});

it('answers 403 without the coupon permission', function (): void {
    [, $viewer, $brand] = couponConsoleAdmin(['platform.access-admin', 'commerce.view-orders']);
    $coupon = couponConsoleCoupon($brand);

    $this->actingAs($viewer)->get(COUPON_CONSOLE.'/coupons')->assertForbidden();
    $this->actingAs($viewer)->post(COUPON_CONSOLE."/coupons/{$coupon->getKey()}/disable")->assertForbidden();
    expect($coupon->fresh()->disabled_at)->toBeNull();
});

it('answers 404 for another operator\'s coupon', function (): void {
    [, $admin] = couponConsoleAdmin();
    $stranger = couponConsoleCoupon(Brand::factory()->for(Operator::factory())->create());

    $this->actingAs($admin)->get(COUPON_CONSOLE."/coupons/{$stranger->getKey()}/edit")->assertNotFound();
    $this->actingAs($admin)->post(COUPON_CONSOLE."/coupons/{$stranger->getKey()}/disable")->assertNotFound();
    expect($stranger->fresh()->disabled_at)->toBeNull();
});

it('names products and labelled variants for the target picker, and nothing for a gone id', function (): void {
    $brand = $this->withBrand();
    $product = productOf($brand, ['name' => 'Con Shirt', 'slug' => 'con-shirt']);
    $variant = ProductVariant::factory()->create(['brand_id' => $brand->getKey(), 'product_id' => $product->getKey(), 'label' => 'XL']);
    ProductVariant::factory()->create(['brand_id' => $brand->getKey(), 'product_id' => $product->getKey(), 'label' => null]);

    $options = collect(app(TargetDirectory::class)->optionsFor((string) $brand->getKey()))
        ->whereIn('kind', ProductTargetProvider::KINDS);

    expect($options->map(fn ($option): string => $option->kind.':'.$option->label)->values()->all())
        ->toBe(['product:Con Shirt', 'product_variant:Con Shirt · XL'])
        ->and(app(TargetDirectory::class)->labelFor('product_variant', $variant->getKey()))->toBe('Con Shirt · XL')
        ->and(app(TargetDirectory::class)->labelFor('product', (string) Str::ulid()))->toBeNull();
});

it('keeps kind and value of a coupon that has been spent, and lets the rest change', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $coupon = couponConsoleCoupon($brand);
    $code = CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'code' => 'SPENT001', 'owner_user_id' => null]);
    CouponRedemption::factory()->create([
        'brand_id' => $brand->getKey(),
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Spent,
        'discount_net' => '5.00',
        'discount_gross' => '5.95',
        'currency' => 'EUR',
    ]);

    $this->actingAs($admin)
        ->put(COUPON_CONSOLE."/coupons/{$coupon->getKey()}", couponConsolePayload(['value' => '20.00']))
        ->assertSessionHasErrors('value');

    $this->actingAs($admin)
        ->put(COUPON_CONSOLE."/coupons/{$coupon->getKey()}", couponConsolePayload(['name' => 'Renamed', 'maxUses' => 50]))
        ->assertSessionHasNoErrors();
    expect($coupon->fresh()->name)->toBe('Renamed');
});

it('answers 404 for a sibling brand\'s coupon to an organiser who works in one brand only', function (): void {
    [$operator] = commerceOperator(['platform.access-admin', 'commerce.manage-coupons']);
    $mine = Brand::factory()->for($operator)->create(['slug' => 'cpn-'.strtolower(Str::random(6))]);
    $sibling = Brand::factory()->for($operator)->create(['slug' => 'cpn-'.strtolower(Str::random(6))]);
    $organiser = brandConsoleUser($mine, ['platform.access-admin', 'commerce.manage-coupons']);
    $theirs = couponConsoleCoupon($sibling, ['name' => 'Sibling coupon']);

    $this->actingAs($organiser->fresh());

    $this->get(COUPON_CONSOLE."/coupons/{$theirs->getKey()}/edit")->assertNotFound();
    $this->post(COUPON_CONSOLE."/coupons/{$theirs->getKey()}/disable")->assertNotFound();
    $this->put(COUPON_CONSOLE."/coupons/{$theirs->getKey()}", couponConsolePayload(['name' => 'Hijacked']))->assertNotFound();

    expect($theirs->fresh()->disabled_at)->toBeNull()
        ->and($theirs->fresh()->name)->toBe('Sibling coupon');
});

it('refuses an audience event of another brand', function (): void {
    [, $admin, $brand] = couponConsoleAdmin();
    $foreign = Event::factory()->create(['brand_id' => Brand::factory()->create()->getKey()]);
    $this->actingAs($admin)->put(COUPON_CONSOLE.'/selection', ['brandId' => $brand->getKey(), 'eventId' => null]);

    $this->actingAs($admin)
        ->post(COUPON_CONSOLE.'/coupons', couponConsolePayload(['audiences' => [['rule' => 'event_audience', 'eventId' => $foreign->getKey()]]]))
        ->assertSessionHasErrors('audiences.0.eventId');
});

it('agrees with CouponStatus::of() on the validity boundaries', function (): void {
    [, , $brand] = couponConsoleAdmin();
    $at = now()->startOfSecond();
    $startsNow = couponConsoleCoupon($brand, ['starts_at' => $at, 'ends_at' => null]);
    $endsNow = couponConsoleCoupon($brand, ['starts_at' => $at->copy()->subDay(), 'ends_at' => $at]);

    foreach ([$startsNow, $endsNow] as $coupon) {
        expect(Coupon::withoutBrandScope()->whereKey($coupon->getKey())->usableAt($at)->exists())
            ->toBe(CouponStatus::of($coupon->fresh(), $at) === CouponStatus::Active);
    }
});
