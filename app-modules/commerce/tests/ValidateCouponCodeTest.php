<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Commerce\Coupons\CouponCheck;
use Konventix\Commerce\Coupons\CouponSubject;
use Konventix\Commerce\Coupons\PricedLine;
use Konventix\Commerce\Coupons\ValidateCouponCode;
use Konventix\Commerce\Enums\CouponAudienceRule;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Platform\Audience\EventAttendance;
use Konventix\Platform\Models\Brand;

/**
 * Spec §5 `ValidateCouponCode` and §12: every refusal reason, and a
 * stranger's personal code answering exactly like an unknown one. The
 * audience rules go through the real Platform contracts with Admission's
 * rows behind them — no fake contributor, so a change to the contributor
 * interface (R7, Task 11) does not touch this file.
 *
 * Event ids are real ULIDs: `coupon_targets.target_id` is `char(26)`.
 * Helper names prefixed `couponCheck*` (.ai/rules/tests.md).
 */
function couponCheckCode(array $coupon = [], array $code = []): CouponCode
{
    return CouponCode::factory()
        ->forCoupon(Coupon::factory()->create($coupon))
        ->create(['code' => 'SOMMER', ...$code]);
}

/** One 19 % gross ticket line (100.00 net = 119.00 gross) for an event. */
function couponCheckLine(?string $eventId = null): PricedLine
{
    return new PricedLine(
        key: 'line-1',
        position: 1,
        unitAmountNet: '100.00',
        quantity: 1,
        taxRate: '19.00',
        display: 'gross',
        subject: new CouponSubject(eventId: $eventId ?? (string) Str::ulid(), registrationTypeId: null, productId: null, variantId: null),
    );
}

/**
 * @param  list<Coupon>  $applied
 */
function couponCheck(Brand $brand, string $payer, string $code = 'SOMMER', array $applied = [], string $gross = '119.00', ?PricedLine $line = null): CouponCheck
{
    return app(ValidateCouponCode::class)->check((string) $brand->getKey(), $code, $payer, [$line ?? couponCheckLine()], $applied, $gross);
}

it('accepts a usable shared code typed any way, and hands back the coupon pricing needs', function (): void {
    $brand = $this->withBrand();
    $code = couponCheckCode();

    $check = couponCheck($brand, (string) Str::ulid(), ' sommer ');

    expect($check->isValid())->toBeTrue()
        ->and($check->refusal)->toBeNull()
        ->and($check->code?->id)->toBe($code->id)
        ->and($check->coupon?->id)->toBe($code->coupon_id)
        ->and($check->coupon?->relationLoaded('targets'))->toBeTrue()
        ->and($check->coupon?->relationLoaded('audiences'))->toBeTrue();
});

it('answers unknown for a code nobody issued, for nothing at all and for another brand\'s code', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    CouponCode::factory()->forCoupon(Coupon::factory()->create(['brand_id' => $other->id]))->create(['code' => 'ELSEWHERE']);
    $payer = (string) Str::ulid();

    expect(couponCheck($brand, $payer, 'NOPE')->refusal)->toBe(CouponRefusal::Unknown)
        ->and(couponCheck($brand, $payer, '   ')->refusal)->toBe(CouponRefusal::Unknown)
        ->and(couponCheck($brand, $payer, 'ELSEWHERE')->refusal)->toBe(CouponRefusal::Unknown);
});

it('answers unknown for a code that normalizes to nothing, such as invalid UTF-8', function (): void {
    $brand = $this->withBrand();
    couponCheckCode();

    expect(couponCheck($brand, (string) Str::ulid(), "\xB1\x31")->refusal)->toBe(CouponRefusal::Unknown)
        ->and(CouponCode::normalize("\xB1\x31"))->toBe('');
});

it('answers a personal code of somebody else exactly like an unknown one', function (): void {
    $brand = $this->withBrand();
    $owner = (string) Str::ulid();
    couponCheckCode(code: ['owner_user_id' => $owner]);

    $stranger = couponCheck($brand, (string) Str::ulid());

    expect($stranger->refusal)->toBe(CouponRefusal::Unknown)
        ->and($stranger->coupon)->toBeNull()
        ->and($stranger->code)->toBeNull()
        ->and(couponCheck($brand, $owner)->isValid())->toBeTrue();
});

it('refuses a switched-off or archived coupon and a switched-off code', function (array $coupon, array $code): void {
    $brand = $this->withBrand();
    couponCheckCode($coupon, $code);

    expect(couponCheck($brand, (string) Str::ulid())->refusal)->toBe(CouponRefusal::Disabled);
})->with([
    'coupon switched off' => [['disabled_at' => '2000-01-01 00:00:00'], []],
    'coupon archived' => [['archived_at' => '2000-01-01 00:00:00'], []],
    'code switched off' => [[], ['disabled_at' => '2000-01-01 00:00:00']],
]);

it('refuses a coupon that has not started and one that has ended', function (): void {
    $brand = $this->withBrand();
    couponCheckCode(['starts_at' => now()->addHour()], ['code' => 'LATER']);
    couponCheckCode(['starts_at' => now()->subWeek(), 'ends_at' => now()->subMinute()], ['code' => 'OVER']);
    $payer = (string) Str::ulid();

    expect(couponCheck($brand, $payer, 'LATER')->refusal)->toBe(CouponRefusal::NotStarted)
        ->and(couponCheck($brand, $payer, 'OVER')->refusal)->toBe(CouponRefusal::Expired);
});

it('counts reserved and spent uses against the coupon and the code, and released ones not at all', function (): void {
    $brand = $this->withBrand();
    $coupon = Coupon::factory()->create(['max_uses' => 2]);
    $shared = CouponCode::factory()->forCoupon($coupon)->create(['code' => 'SHARED']);
    $single = CouponCode::factory()->forCoupon($coupon)->create(['code' => 'SINGLE', 'max_uses' => 1]);
    $payer = (string) Str::ulid();

    CouponRedemption::factory()->forCode($single)->create(['state' => CouponRedemptionState::Reserved]);
    CouponRedemption::factory()->forCode($shared)->create([
        'state' => CouponRedemptionState::Released,
        'released_at' => now(),
        'released_reason' => 'payment_window_expired',
    ]);

    // SINGLE is used up on its own; the coupon has one of its two uses left.
    expect(couponCheck($brand, $payer, 'SINGLE')->refusal)->toBe(CouponRefusal::Exhausted)
        ->and(couponCheck($brand, $payer, 'SHARED')->isValid())->toBeTrue();

    CouponRedemption::factory()->forCode($shared)->create(['state' => CouponRedemptionState::Spent, 'spent_at' => now()]);

    expect(couponCheck($brand, $payer, 'SHARED')->refusal)->toBe(CouponRefusal::Exhausted);
});

it('refuses a person who already used their share, and nobody else', function (): void {
    $brand = $this->withBrand();
    $code = couponCheckCode(['max_uses_per_person' => 1]);
    $payer = (string) Str::ulid();
    CouponRedemption::factory()->forCode($code)->forPayer($payer)->create(['state' => CouponRedemptionState::Spent, 'spent_at' => now()]);

    expect(couponCheck($brand, $payer)->refusal)->toBe(CouponRefusal::PerPersonExhausted)
        ->and(couponCheck($brand, (string) Str::ulid())->isValid())->toBeTrue();
});

it('asks EventAudience for an event_audience rule', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $holder = (string) Str::ulid();
    $code = couponCheckCode();
    CouponAudience::factory()->forCoupon($code->coupon)->create(['rule' => CouponAudienceRule::EventAudience, 'event_id' => $eventId]);
    // Admission's contributor: a held ticket for the event (D-AUD-01).
    Admission::factory()->assigned($holder)->create(['event_id' => $eventId]);

    expect(couponCheck($brand, $holder)->isValid())->toBeTrue()
        ->and(couponCheck($brand, (string) Str::ulid())->refusal)->toBe(CouponRefusal::Audience);
});

it('asks EventAttendance for an event_attended rule, and fails closed without a binding', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $guest = (string) Str::ulid();
    $code = couponCheckCode();
    CouponAudience::factory()->forCoupon($code->coupon)->create(['rule' => CouponAudienceRule::EventAttended, 'event_id' => $eventId]);
    $ticket = Admission::factory()->assigned($guest)->create(['event_id' => $eventId]);
    CheckIn::factory()->create(['admission_id' => $ticket->id, 'registration_id' => $ticket->registration_id]);

    expect(couponCheck($brand, $guest)->isValid())->toBeTrue()
        ->and(couponCheck($brand, (string) Str::ulid())->refusal)->toBe(CouponRefusal::Audience);

    app()->offsetUnset(EventAttendance::class);

    expect(couponCheck($brand, $guest)->refusal)->toBe(CouponRefusal::Audience);
});

it('lets any one of several audience rows admit a person', function (): void {
    $brand = $this->withBrand();
    $summer = (string) Str::ulid();
    $winter = (string) Str::ulid();
    $holder = (string) Str::ulid();
    $code = couponCheckCode();
    CouponAudience::factory()->forCoupon($code->coupon)->create(['rule' => CouponAudienceRule::EventAttended, 'event_id' => $summer]);
    CouponAudience::factory()->forCoupon($code->coupon)->create(['rule' => CouponAudienceRule::EventAudience, 'event_id' => $winter]);
    Admission::factory()->assigned($holder)->create(['event_id' => $winter]);

    expect(couponCheck($brand, $holder)->isValid())->toBeTrue();
});

it('refuses a code whose targets match no line', function (): void {
    $brand = $this->withBrand();
    $ticketEvent = (string) Str::ulid();
    $code = couponCheckCode();
    CouponTarget::factory()->forCoupon($code->coupon)->create(['kind' => CouponTargetKind::Event, 'target_id' => (string) Str::ulid()]);
    $payer = (string) Str::ulid();

    expect(couponCheck($brand, $payer, line: couponCheckLine($ticketEvent))->refusal)->toBe(CouponRefusal::NoEligibleLine);

    CouponTarget::factory()->forCoupon($code->coupon)->create(['kind' => CouponTargetKind::Event, 'target_id' => $ticketEvent]);

    expect(couponCheck($brand, $payer, line: couponCheckLine($ticketEvent))->isValid())->toBeTrue();
});

it('compares the minimum order with the total before any coupon', function (): void {
    $brand = $this->withBrand();
    couponCheckCode(['min_order_gross' => '50.00']);
    $payer = (string) Str::ulid();

    expect(couponCheck($brand, $payer, gross: '49.99')->refusal)->toBe(CouponRefusal::MinOrder)
        ->and(couponCheck($brand, $payer, gross: '50.00')->isValid())->toBeTrue();
});

it('lets a code join others only when every side combines, and a coupon count once', function (): void {
    $brand = $this->withBrand();
    $alone = Coupon::factory()->create();
    $stacking = Coupon::factory()->combinable()->create();
    $other = Coupon::factory()->combinable()->create();
    CouponCode::factory()->forCoupon($alone)->create(['code' => 'ALONE']);
    CouponCode::factory()->forCoupon($stacking)->create(['code' => 'STACK']);
    CouponCode::factory()->forCoupon($stacking)->create(['code' => 'STACKTOO']);
    $payer = (string) Str::ulid();

    expect(couponCheck($brand, $payer, 'ALONE', applied: [$other])->refusal)->toBe(CouponRefusal::NotCombinable)
        ->and(couponCheck($brand, $payer, 'STACK', applied: [$alone])->refusal)->toBe(CouponRefusal::NotCombinable)
        ->and(couponCheck($brand, $payer, 'STACKTOO', applied: [$stacking])->refusal)->toBe(CouponRefusal::NotCombinable)
        ->and(couponCheck($brand, $payer, 'STACK', applied: [$other])->isValid())->toBeTrue()
        ->and(couponCheck($brand, $payer, 'ALONE')->isValid())->toBeTrue();
});

it('lists the person\'s usable personal codes with uses left, oldest first', function (): void {
    $brand = $this->withBrand();
    $person = (string) Str::ulid();
    $usable = CouponCode::factory()->forCoupon(Coupon::factory()->create(['name' => 'Summer guests']))->personal($person)->create();
    CouponCode::factory()->forCoupon(Coupon::factory()->create())->personal((string) Str::ulid())->create();
    CouponCode::factory()->forCoupon(Coupon::factory()->create())->create();
    CouponCode::factory()->forCoupon(Coupon::factory()->create(['starts_at' => now()->subWeek(), 'ends_at' => now()->subMinute()]))->personal($person)->create();
    CouponCode::factory()->forCoupon(Coupon::factory()->create())->personal($person)->create(['disabled_at' => now()]);
    $usedUp = CouponCode::factory()->forCoupon(Coupon::factory()->create(['max_uses_per_person' => 1]))->personal($person)->create();
    CouponRedemption::factory()->forCode($usedUp)->forPayer($person)->create(['state' => CouponRedemptionState::Spent, 'spent_at' => now()]);

    $available = app(ValidateCouponCode::class)->availablePersonalCodes((string) $brand->getKey(), $person);

    expect($available->pluck('id')->all())->toBe([$usable->id])
        ->and($available->first()?->relationLoaded('coupon'))->toBeTrue()
        ->and($available->first()?->coupon->name)->toBe('Summer guests');
});

it('says whether the brand takes typed codes at all', function (): void {
    $brand = $this->withBrand();
    $validator = app(ValidateCouponCode::class);
    CouponCode::factory()->forCoupon(Coupon::factory()->create())->personal((string) Str::ulid())->create();
    CouponCode::factory()->forCoupon(Coupon::factory()->create(['disabled_at' => now()]))->create();

    expect($validator->acceptsSharedCodes((string) $brand->getKey()))->toBeFalse();

    CouponCode::factory()->forCoupon(Coupon::factory()->create())->create();

    expect($validator->acceptsSharedCodes((string) $brand->getKey()))->toBeTrue();
});

it('names every refusal, in German for a German buyer', function (): void {
    app()->setLocale('de');

    expect(CouponRefusal::Unknown->message())->toBe('Dieser Code ist ungültig.')
        ->and(CouponRefusal::PerPersonExhausted->message())->toBe('Du hast diesen Code bereits genutzt.')
        ->and(CouponRefusal::NotCombinable->message())->toBe('Dieser Code lässt sich nicht mit deinen anderen Codes kombinieren.');

    foreach (CouponRefusal::cases() as $refusal) {
        expect($refusal->message())->not->toBe('');
    }
});
