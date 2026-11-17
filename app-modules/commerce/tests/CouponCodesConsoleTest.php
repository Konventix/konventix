<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Coupons\CouponCodeGenerator;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Registration;

/**
 * Codes, personal issuing and redemptions (coupons spec §9, #440). The
 * queue runs `sync` in tests, so an issued batch is written the moment the
 * issuing request commits.
 */
const COUPON_CODES = 'http://admin.commerce.test/admin';

/** @return array{0: User, 1: Brand, 2: Coupon} */
function couponCodesSetup(array $permissions = ['platform.access-admin', 'commerce.manage-coupons']): array
{
    [, $admin] = commerceOperator($permissions);
    $brand = test()->withBrand();

    $coupon = Coupon::factory()->create([
        'brand_id' => $brand->getKey(),
        'name' => 'Summer regulars',
        'kind' => CouponKind::Percent,
        'value' => '15.00',
        'combinable' => true,
        'starts_at' => now()->subDay(),
        'ends_at' => null,
        'disabled_at' => null,
        'archived_at' => null,
    ]);

    return [$admin, $brand, $coupon];
}

function couponCodesMember(Brand $brand, string $email, ?string $username = null): User
{
    $user = User::factory()->create(['email' => $email, ...($username === null ? [] : ['username' => $username])]);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $user->getKey()]);

    return $user;
}

it('adds a shared code, normalised, and refuses a short or taken one', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes", ['code' => ' winter lan ', 'maxUses' => 50])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $code = CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->sole();
    expect($code->code)->toBe('WINTERLAN')
        ->and($code->max_uses)->toBe(50)
        ->and($code->owner_user_id)->toBeNull();

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes", ['code' => 'abc'])
        ->assertSessionHasErrors('code');

    $other = Coupon::factory()->create(['brand_id' => $brand->getKey(), 'name' => 'Other', 'kind' => CouponKind::Percent, 'value' => '5.00', 'starts_at' => now()]);
    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$other->getKey()}/codes", ['code' => 'winterlan'])
        ->assertSessionHasErrors('code');
});

it('generates single-use codes from the unambiguous alphabet, and exports them', function (): void {
    [$admin, , $coupon] = couponCodesSetup();

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/generate", ['count' => 25])
        ->assertRedirect();

    $codes = CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->get();

    expect($codes)->toHaveCount(25)
        ->and($codes->pluck('code')->unique())->toHaveCount(25)
        ->and($codes->every(fn (CouponCode $code): bool => preg_match('/^['.CouponCodeGenerator::ALPHABET.']{10}$/', $code->code) === 1))->toBeTrue()
        ->and($codes->every(fn (CouponCode $code): bool => $code->max_uses === 1 && $code->owner_user_id === null))->toBeTrue();

    $csv = $this->actingAs($admin)
        ->get(COUPON_CODES."/coupons/{$coupon->getKey()}/codes.csv")
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8')
        ->streamedContent();

    expect(str_getcsv(strtok($csv, "\n")))->toBe(['code', 'owner_user_id', 'max_uses', 'uses', 'disabled'])
        ->and(substr_count($csv, "\n"))->toBe(26);

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/generate", ['count' => 1001])
        ->assertSessionHasErrors('count');
});

it('issues personal codes to picked accounts, pasted addresses and an event\'s people — once per person', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    $picked = couponCodesMember($brand, 'picked@example.test');
    $pasted = couponCodesMember($brand, 'pasted@example.test');
    $attendee = couponCodesMember($brand, 'attendee@example.test');
    $outsider = User::factory()->create(['email' => 'outsider@example.test']); // no membership of this brand
    $event = Event::factory()->create(['brand_id' => $brand->getKey(), 'name' => 'Summer LAN 2026']);
    Registration::factory()->forRegistrant((string) $attendee->getKey())->confirmed()->create(['event_id' => $event->getKey()]);

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/issue", [
            'userIds' => [(string) $picked->getKey(), (string) $outsider->getKey()],
            'emails' => "PASTED@example.test, nobody@example.test\nnot-an-address",
            'eventIds' => [$event->getKey()],
            'notify' => false,
        ])
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

    $owners = CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->pluck('owner_user_id')->map(strval(...))->sort()->values()->all();
    $expected = collect([$picked, $pasted, $attendee])->map(fn (User $user): string => (string) $user->getKey())->sort()->values()->all();

    expect($owners)->toBe($expected)
        ->and(session('inertia.flash_data')['toast']['message'])->toContain('nobody@example.test')->toContain('not-an-address');

    // Issuing again adds only the people who hold no code yet.
    $late = couponCodesMember($brand, 'late@example.test');
    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/issue", [
            'userIds' => [(string) $picked->getKey(), (string) $late->getKey()],
            'notify' => false,
        ])
        ->assertRedirect();

    expect(CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->count())->toBe(4);
});

it('refuses an issue request that names nobody', function (): void {
    [$admin, , $coupon] = couponCodesSetup();

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/issue", ['emails' => '', 'notify' => false])
        ->assertSessionHasErrors('recipients');
});

it('lists the codes with owner and uses, and switches one off', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    $owner = couponCodesMember($brand, 'owner@example.test', 'code-owner');
    $code = CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'code' => 'OWNER001', 'owner_user_id' => (string) $owner->getKey(), 'max_uses' => null]);
    CouponRedemption::factory()->create([
        'brand_id' => $brand->getKey(),
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) $owner->getKey(),
        'state' => CouponRedemptionState::Reserved,
        'discount_net' => '1.00',
        'discount_gross' => '1.19',
        'currency' => 'EUR',
    ]);

    $this->actingAs($admin)
        ->get(COUPON_CODES."/coupons/{$coupon->getKey()}/codes")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/coupons/Codes')
            ->where('codes.data.0.code', 'OWNER001')
            ->where('codes.data.0.ownerName', $owner->name)
            ->where('codes.data.0.ownerUsername', 'code-owner')
            ->where('codes.data.0.uses', 1));

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/{$code->getKey()}/disable")
        ->assertRedirect();

    expect($code->fresh()->disabled_at)->not->toBeNull();
});

it('lists redemptions and gives a spent use back with a reason', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    $code = CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'code' => 'SHARED01', 'owner_user_id' => null]);
    $redemption = CouponRedemption::factory()->create([
        'brand_id' => $brand->getKey(),
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Spent,
        'discount_net' => '5.00',
        'discount_gross' => '5.95',
        'currency' => 'EUR',
        'spent_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(COUPON_CODES."/coupons/{$coupon->getKey()}/redemptions")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/coupons/Redemptions')
            ->where('redemptions.data.0.code', 'SHARED01')
            ->where('redemptions.data.0.state', 'spent')
            ->where('redemptions.data.0.canGiveBack', true));

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/redemptions/{$redemption->getKey()}/give-back", ['reason' => 'Event cancelled for this person'])
        ->assertRedirect();

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Released)
        ->and($redemption->fresh()->released_reason)->toBe('Event cancelled for this person');
});

it('searches only accounts of the coupon\'s brand', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    couponCodesMember($brand, 'erika@example.test');
    User::factory()->create(['email' => 'erika.elsewhere@example.test']);

    $this->actingAs($admin)
        ->getJson(COUPON_CODES."/coupons/{$coupon->getKey()}/users?q=erika")
        ->assertOk()
        ->assertJsonCount(1, 'users')
        ->assertJsonPath('users.0.email', 'erika@example.test');
});

it('refuses every code operation without the coupon permission', function (): void {
    [$viewer, , $coupon] = couponCodesSetup(['platform.access-admin', 'commerce.view-orders']);

    $this->actingAs($viewer)->get(COUPON_CODES."/coupons/{$coupon->getKey()}/codes")->assertForbidden();
    $this->actingAs($viewer)->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/generate", ['count' => 5])->assertForbidden();
    $this->actingAs($viewer)->get(COUPON_CODES."/coupons/{$coupon->getKey()}/codes.csv")->assertForbidden();

    expect(CouponCode::withoutBrandScope()->count())->toBe(0);
});

it('offers give-back for a reserved use only while no order holds it', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    $code = CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'code' => 'SHARED03', 'owner_user_id' => null]);
    $base = [
        'brand_id' => $brand->getKey(),
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'state' => CouponRedemptionState::Reserved,
        'discount_net' => '5.00',
        'discount_gross' => '5.95',
        'currency' => 'EUR',
    ];
    CouponRedemption::factory()->create($base + ['payer_user_id' => (string) Str::ulid(), 'order_id' => null, 'registration_id' => (string) Str::ulid(), 'created_at' => now()->subMinute()]);
    CouponRedemption::factory()->create($base + ['payer_user_id' => (string) Str::ulid(), 'order_id' => Order::factory()->create()->getKey(), 'created_at' => now()]);

    $rows = collect(
        $this->actingAs($admin)->get(COUPON_CODES."/coupons/{$coupon->getKey()}/redemptions")->assertOk()->viewData('page')['props']['redemptions']['data'],
    );

    expect($rows->pluck('canGiveBack', 'orderId')->all())->toHaveCount(2)
        ->and($rows->firstWhere('orderId', null)['canGiveBack'])->toBeTrue()
        ->and($rows->whereNotNull('orderId')->first()['canGiveBack'])->toBeFalse();
});

it('answers a give-back of a reserved use that an order holds with a validation error', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    $code = CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'code' => 'SHARED02', 'owner_user_id' => null]);
    $redemption = CouponRedemption::factory()->create([
        'brand_id' => $brand->getKey(),
        'coupon_id' => $coupon->getKey(),
        'coupon_code_id' => $code->getKey(),
        'payer_user_id' => (string) Str::ulid(),
        'order_id' => Order::factory()->create()->getKey(),
        'state' => CouponRedemptionState::Reserved,
        'discount_net' => '5.00',
        'discount_gross' => '5.95',
        'currency' => 'EUR',
    ]);

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/redemptions/{$redemption->getKey()}/give-back", ['reason' => 'Too late'])
        ->assertSessionHasErrors('reason');

    expect($redemption->fresh()->state)->toBe(CouponRedemptionState::Reserved);
});

it('refuses a pasted list beyond the cap instead of cutting it', function (): void {
    [$admin, , $coupon] = couponCodesSetup();
    $emails = collect(range(1, 501))->map(fn (int $i): string => "p{$i}@example.test")->implode("\n");

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/issue", ['emails' => $emails, 'notify' => false])
        ->assertSessionHasErrors('emails');
});

it('matches a pasted address exactly even when more than five members contain it', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();
    foreach (range(1, 8) as $i) {
        couponCodesMember($brand, "anna{$i}@example.test.org");
    }
    $exact = couponCodesMember($brand, 'anna@example.test');

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes/issue", ['emails' => 'ANNA@example.test', 'notify' => false])
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect(CouponCode::withoutBrandScope()->where('coupon_id', $coupon->getKey())->pluck('owner_user_id')->map(strval(...))->all())
        ->toBe([(string) $exact->getKey()]);
});

it('refuses a shared code with a leading dash and neutralises formula cells in the export', function (): void {
    [$admin, $brand, $coupon] = couponCodesSetup();

    $this->actingAs($admin)
        ->post(COUPON_CODES."/coupons/{$coupon->getKey()}/codes", ['code' => '-1+1-AAA'])
        ->assertSessionHasErrors('code');

    CouponCode::factory()->create(['brand_id' => $brand->getKey(), 'coupon_id' => $coupon->getKey(), 'code' => '=CMD-1', 'owner_user_id' => null]);

    $csv = $this->actingAs($admin)
        ->get(COUPON_CODES."/coupons/{$coupon->getKey()}/codes.csv")
        ->streamedContent();

    expect($csv)->toContain("'=CMD-1");
});
