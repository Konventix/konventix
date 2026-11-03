<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\WritePersonalCouponCodes;
use Konventix\Commerce\Coupons\CouponOffers;
use Konventix\Commerce\Coupons\ValidateCouponCode;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Queries\MyCouponCodesQuery;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\RegistrationType;

/**
 * "My account → Coupons" and the registration form's hint (#440, coupons
 * spec §6). Helper names prefixed `myCoupons`: Pest helpers are
 * process-global (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $coupon
 */
function myCouponsCode(User $owner, string $code, array $coupon = [], ?string $eventId = null, ?int $maxUses = null): CouponCode
{
    $model = Coupon::factory()->create([
        'name' => 'Winter LAN',
        'kind' => CouponKind::Percent,
        'value' => '15.00',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'disabled_at' => null,
        'archived_at' => null,
        ...$coupon,
    ]);

    if ($eventId !== null) {
        CouponTarget::factory()->create([
            'coupon_id' => $model->getKey(),
            'kind' => CouponTargetKind::Event,
            'target_id' => $eventId,
        ]);
    }

    return CouponCode::factory()->create([
        'coupon_id' => $model->getKey(),
        'code' => $code,
        'owner_user_id' => $owner->getKey(),
        'max_uses' => $maxUses,
        'disabled_at' => null,
    ]);
}

/** @return array<string, mixed> the props of Commerce's `registration.coupons` contribution */
function myCouponsSlotProps(AssertableInertia $page): array
{
    $slot = collect($page->toArray()['props']['couponSlots'])->firstWhere('component', 'commerce/RegistrationCouponCodes');

    return $slot['props'];
}

it('lists the signed-in person\'s personal codes on this brand, usable first', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();

    myCouponsCode($me, 'OLD1', ['starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
    $used = myCouponsCode($me, 'USED1', maxUses: 1);
    CouponRedemption::factory()->create([
        'coupon_id' => $used->coupon_id,
        'coupon_code_id' => $used->getKey(),
        'payer_user_id' => $me->getKey(),
        'state' => CouponRedemptionState::Spent,
        'spent_at' => now(),
    ]);
    myCouponsCode($me, 'SOON1', ['starts_at' => now()->addWeek()]);
    myCouponsCode($me, 'WINTER15');
    myCouponsCode(User::factory()->create(), 'THEIRS1');

    $this->withBrand(Brand::factory()->create());
    myCouponsCode($me, 'ELSEWHERE1');
    $this->withBrand($brand);

    $this->actingAs($me)
        ->get('/my/coupons')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Coupons')
            ->has('coupons', 4)
            ->where('coupons.0.code', 'WINTER15')
            ->where('coupons.0.status', 'usable')
            ->where('coupons.0.name', 'Winter LAN')
            ->where('coupons.1.code', 'SOON1')
            ->where('coupons.1.status', 'upcoming')
            ->where('coupons.2.code', 'USED1')
            ->where('coupons.2.status', 'used')
            ->where('coupons.3.code', 'OLD1')
            ->where('coupons.3.status', 'expired'));
});

it('names what a code applies to and until when', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $event = Event::factory()->create(['name' => 'Winter LAN 2026']);
    $everything = myCouponsCode($me, 'ALL10');
    $winter = myCouponsCode($me, 'WINTER15', ['ends_at' => now()->addMonth()->startOfDay()], eventId: $event->getKey());

    $this->actingAs($me)
        ->get('/my/coupons')
        ->assertInertia(function (AssertableInertia $page) use ($winter): void {
            $rows = collect($page->toArray()['props']['coupons'])->keyBy('code');

            expect($rows['WINTER15']['appliesTo'])->toBe(['Winter LAN 2026'])
                ->and($rows['ALL10']['appliesTo'])->toBe([])
                ->and($rows['WINTER15']['validUntil'])->toBe($winter->coupon->ends_at->toIso8601String())
                ->and($rows['WINTER15']['summary'])->toBeString()->not->toBe('');
        });
});

it('reads only the signed-in person\'s codes through MyCouponCodesQuery, nothing as a system actor, and refuses a guest', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = myCouponsCode($me, 'WINTER15');
    myCouponsCode(User::factory()->create(), 'THEIRS1');

    expect(app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->query(MyCouponCodesQuery::class)->count())->toBe(0);
    expect(fn () => app(ActionDispatcher::class)->query(MyCouponCodesQuery::class))->toThrow(MissingActor::class);

    $this->actingAs($me);

    expect(app(ActionDispatcher::class)->query(MyCouponCodesQuery::class)->pluck('id')->all())->toBe([$mine->getKey()]);
});

it('sends a guest to the login page', function (): void {
    $this->withBrand();

    $this->get('/my/coupons')->assertRedirect('/login');
});

it('appears in the account menu for a signed-in member', function (): void {
    $this->withBrand();

    $this->actingAs(User::factory()->create())
        ->get('/my/coupons')
        ->assertInertia(fn (AssertableInertia $page) => expect(collect($page->toArray()['props']['accountNav'])->pluck('label')->all())->toContain('My coupons'));
});

it('tells an instant registrant on the form which of their coupons fit this event', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $event = Event::factory()->create();
    $type = RegistrationType::factory()->forEvent($event->getKey())->settlement(RegistrationSettlement::Instant)->priced()->create();
    myCouponsCode($me, 'WINTER15', eventId: $event->getKey());
    myCouponsCode($me, 'SUMMER10', eventId: (string) Event::factory()->create()->getKey());

    $this->actingAs($me)
        ->get("/events/{$type->event_id}/register/{$type->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => expect(myCouponsSlotProps($page)['mode'])->toBe('hint')
            ->and(collect(myCouponsSlotProps($page)['available'])->pluck('code')->all())->toBe(['WINTER15']));
});

it('gives an invoice-settled form its code field instead of the hint, and an instant registrant who holds none nothing', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $event = Event::factory()->create();
    $invoiced = RegistrationType::factory()->forEvent($event->getKey())->invoiceSettled()->create();
    $instant = RegistrationType::factory()->forEvent($event->getKey())->settlement(RegistrationSettlement::Instant)->priced()->create();
    myCouponsCode($me, 'WINTER15', eventId: $event->getKey());

    $this->actingAs($me)
        ->get("/events/{$invoiced->event_id}/register/{$invoiced->id}")
        ->assertInertia(fn (AssertableInertia $page) => expect(myCouponsSlotProps($page)['mode'])->toBe('field'));

    $this->actingAs(User::factory()->create())
        ->get("/events/{$instant->event_id}/register/{$instant->id}")
        ->assertInertia(fn (AssertableInertia $page) => expect(myCouponsSlotProps($page)['mode'])->toBe('none'));
});

it('shows a switched-off or archived code as switched off, not expired', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    myCouponsCode($me, 'OFF1', ['disabled_at' => now()]);
    myCouponsCode($me, 'ARCH1', ['archived_at' => now()]);

    $this->actingAs($me)
        ->get('/my/coupons')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $rows = collect($page->toArray()['props']['coupons'])->pluck('status', 'code');

            expect($rows['OFF1'])->toBe('switched_off')->and($rows['ARCH1'])->toBe('switched_off');
        });
});

it('answers 404 on a host that resolves no brand', function (): void {
    $this->withBrand();

    $this->actingAs(User::factory()->create())
        ->get('http://nowhere.example.test/my/coupons')
        ->assertNotFound();
});

it('asks for the uses of all a person\'s codes in a fixed number of queries, however many there are (#443)', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();
    $validate = app(ValidateCouponCode::class);

    $redemptionQueries = function () use ($validate, $brand, $me): int {
        $count = 0;

        DB::listen(function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, 'from "coupon_redemptions"')) {
                $count++;
            }
        });

        $validate->availablePersonalCodes((string) $brand->getKey(), (string) $me->getKey());

        return $count;
    };

    myCouponsCode($me, 'ONE1', ['max_uses' => 5, 'max_uses_per_person' => 2], maxUses: 3);
    $one = $redemptionQueries();

    foreach (['TWO2', 'TRE3', 'FOR4', 'FIV5'] as $code) {
        myCouponsCode($me, $code, ['max_uses' => 5, 'max_uses_per_person' => 2], maxUses: 3);
    }

    expect($one)->toBeGreaterThan(0)->and($redemptionQueries())->toBe($one);
});

it('leaves out a code whose coupon, code or person limit is used up, and keeps the rest (#443)', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();
    $someone = User::factory()->create();
    $spend = function (CouponCode $code, User $payer): void {
        CouponRedemption::factory()->create([
            'coupon_id' => $code->coupon_id,
            'coupon_code_id' => $code->getKey(),
            'payer_user_id' => $payer->getKey(),
            'state' => CouponRedemptionState::Reserved,
        ]);
    };

    $byCode = myCouponsCode($me, 'BYCODE', maxUses: 1);
    $byCoupon = myCouponsCode($me, 'BYCOUPON', ['max_uses' => 1]);
    $byPerson = myCouponsCode($me, 'BYPERSON', ['max_uses_per_person' => 1]);
    myCouponsCode($me, 'FREE1', ['max_uses' => 2, 'max_uses_per_person' => 2], maxUses: 2);
    $spend($byCode, $me);
    // Somebody else took the coupon's only use; the code is mine, the use is gone.
    $spend($byCoupon, $someone);
    $spend($byPerson, $me);

    $available = app(ValidateCouponCode::class)
        ->availablePersonalCodes((string) $brand->getKey(), (string) $me->getKey());

    expect($available->pluck('code')->all())->toBe(['FREE1']);
});

it('offers the cart the usable personal codes that are not applied yet, through CouponOffers (#443)', function (): void {
    $brand = $this->withBrand();
    $me = User::factory()->create();
    myCouponsCode($me, 'APPLIED1');
    $open = myCouponsCode($me, 'OPEN1', ['name' => 'Open deal']);
    $applied = CouponCode::query()->where('code', 'APPLIED1')->sole();

    $offers = app(CouponOffers::class)
        ->personalForCart((string) $brand->getKey(), (string) $me->getKey(), 'EUR', [(string) $applied->getKey()]);

    expect($offers)->toHaveCount(1)
        ->and($offers[0]->code)->toBe('OPEN1')
        ->and($offers[0]->name)->toBe('Open deal')
        ->and($offers[0]->summary)->toBe('15 % off')
        ->and($offers[0]->validUntil)->toBe($open->coupon->ends_at?->toIso8601String());
});

it('logs the people a personal-code batch could not give a code to, instead of skipping them silently (#443)', function (): void {
    $brand = $this->withBrand();
    $coupon = myCouponsCode(User::factory()->create(), 'SEED1')->coupon;
    $racer = User::factory()->create();
    $fine = User::factory()->create();
    $raced = false;

    // The other batch lands between this one's "who has a code" read and its
    // insert — the moment the unique (coupon, owner) index decides.
    DB::listen(function (QueryExecuted $query) use (&$raced, $coupon, $racer): void {
        if ($raced || ! str_contains($query->sql, 'from "coupon_codes"') || ! str_contains($query->sql, '"code" in')) {
            return;
        }

        $raced = true;
        CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'owner_user_id' => $racer->getKey(), 'code' => 'RACED12345']);
    });

    Log::spy();

    $created = app(ActionDispatcher::class)->as(Actor::system('commerce:coupons'))
        ->dispatch(WritePersonalCouponCodes::class, $coupon, [(string) $racer->getKey(), (string) $fine->getKey()]);

    expect($created)->toHaveCount(1)
        ->and($created[0]->owner_user_id)->toBe($fine->getKey());

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['coupon_id'] === $coupon->getKey()
        && $context['skipped_user_ids'] === [(string) $racer->getKey()])->once();
});
