<?php

declare(strict_types=1);

use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddSharedCouponCode;
use Konventix\Commerce\Actions\DisableCoupon;
use Konventix\Commerce\Actions\GenerateCouponCodes;
use Konventix\Commerce\Actions\IssuePersonalCouponCodes;
use Konventix\Commerce\Actions\SaveCoupon;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Jobs\IssuePersonalCouponCodesJob;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * The coupon half of the Token API (#440, coupons spec §6): management
 * only, through the console's Actions and Queries. A token holds roles
 * (ADR-0073), so `commerce.manage-coupons` is the whole gate (R6). Helper
 * names prefixed `couponApi` (.ai/rules/tests.md).
 *
 * @param  list<string>  $permissions
 * @return array{0: Brand, 1: string}
 */
function couponApiFixture(array $permissions = ['commerce.manage-coupons']): array
{
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return [$brand, $secret];
}

/**
 * A valid `SaveCouponData` body — property names as Task 10 declared them.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function couponApiBody(array $overrides = []): array
{
    return [
        'name' => 'Early bird',
        'kind' => 'percent',
        'value' => '15.00',
        'combinable' => true,
        'startsAt' => now()->subDay()->toIso8601String(),
        'endsAt' => null,
        'minOrderGross' => null,
        'maxUses' => 100,
        'maxUsesPerPerson' => 1,
        'maxUnitsPerOrder' => null,
        'targets' => [],
        'audiences' => [],
        ...$overrides,
    ];
}

/** @param  array<string, mixed>  $attributes */
function couponApiCoupon(array $attributes = []): Coupon
{
    return Coupon::factory()->create([
        'name' => 'Early bird',
        'kind' => CouponKind::Percent,
        'value' => '10.00',
        'starts_at' => now()->subDay(),
        'ends_at' => null,
        'disabled_at' => null,
        'archived_at' => null,
        ...$attributes,
    ]);
}

it('creates a coupon with its targets and audience, then lists it', function (): void {
    [$brand, $secret] = couponApiFixture();
    $eventId = (string) Event::factory()->create(['brand_id' => $brand->getKey()])->getKey();

    $id = $this->postJson(apiUrl('brands/sxlan/coupons'), couponApiBody([
        'targets' => [['kind' => 'event', 'targetId' => $eventId]],
        'audiences' => [['rule' => 'event_attended', 'eventId' => $eventId]],
    ]), apiHeaders($secret))
        ->assertStatus(201)
        ->assertJsonPath('data.kind', 'percent')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.targets.0.targetId', $eventId)
        ->assertJsonPath('data.audiences.0.rule', 'event_attended')
        ->json('data.id');

    $this->getJson(apiUrl('brands/sxlan/coupons'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.uses', 0);
});

it('changes a coupon and switches it off', function (): void {
    [, $secret] = couponApiFixture();
    $coupon = couponApiCoupon();

    $this->putJson(apiUrl("brands/sxlan/coupons/{$coupon->getKey()}"), couponApiBody(['name' => 'Crew']), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.name', 'Crew');

    $this->postJson(apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/disable"), [], apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.status', 'disabled');

    expect($coupon->refresh()->disabled_at)->not->toBeNull();
});

it('filters the list by status and by event', function (): void {
    [, $secret] = couponApiFixture();
    $eventId = (string) Str::ulid();
    $active = couponApiCoupon();
    CouponTarget::factory()->create(['coupon_id' => $active->getKey(), 'kind' => CouponTargetKind::Event, 'target_id' => $eventId]);
    $scheduled = couponApiCoupon(['starts_at' => now()->addWeek()]);
    $expired = couponApiCoupon(['starts_at' => now()->subMonth(), 'ends_at' => now()->subDay()]);
    $off = couponApiCoupon(['disabled_at' => now()]);

    $ids = fn (string $query): array => collect($this->getJson(apiUrl('brands/sxlan/coupons'.$query), apiHeaders($secret))->assertOk()->json('data'))
        ->pluck('id')->all();

    expect($ids('?status=active'))->toBe([$active->getKey()])
        ->and($ids('?status=scheduled'))->toBe([$scheduled->getKey()])
        ->and($ids('?status=expired'))->toBe([$expired->getKey()])
        ->and($ids('?status=disabled'))->toBe([$off->getKey()])
        ->and($ids('?event='.$eventId))->toBe([$active->getKey()]);
});

it('adds a shared code, generates single-use codes and queues personal codes', function (): void {
    [$brand, $secret] = couponApiFixture();
    Queue::fake();
    $coupon = couponApiCoupon();
    $url = apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/codes");
    [$ana, $ben] = User::factory()->count(2)->create()->all();
    foreach ([$ana, $ben] as $member) {
        BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $member->getKey()]);
    }

    $this->postJson($url, ['mode' => 'shared', 'code' => 'early2026', 'maxUses' => 50], apiHeaders($secret))
        ->assertStatus(201)
        ->assertJsonPath('data.codes.0.code', 'EARLY2026')
        ->assertJsonPath('data.codes.0.maxUses', 50);

    $generated = $this->postJson($url, ['mode' => 'generate', 'count' => 3], apiHeaders($secret))
        ->assertStatus(201)
        ->json('data.codes');

    expect($generated)->toHaveCount(3);
    foreach ($generated as $row) {
        expect($row['code'])->toMatch('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{10}$/');
    }

    $this->postJson($url, ['mode' => 'personal', 'userIds' => [$ana->getKey(), $ben->getKey()], 'notify' => true], apiHeaders($secret))
        ->assertStatus(201)
        ->assertJsonPath('data.codes', [])
        ->assertJsonPath('data.queued', 2);

    Queue::assertPushed(IssuePersonalCouponCodesJob::class);
});

it('refuses an unknown code mode and a shared code shorter than four characters', function (): void {
    [, $secret] = couponApiFixture();
    $coupon = couponApiCoupon();
    $url = apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/codes");

    $this->postJson($url, ['mode' => 'gift'], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    $this->postJson($url, ['mode' => 'shared', 'code' => 'AB1'], apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');

    expect(CouponCode::withoutBrandScope()->count())->toBe(0);
});

it('answers an Action-thrown validation error with 422 and writes nothing', function (): void {
    [, $secret] = couponApiFixture();
    $coupon = couponApiCoupon();
    $url = apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/codes");

    $this->postJson($url, ['mode' => 'shared', 'code' => 'EARLY2026'], apiHeaders($secret))->assertStatus(201);

    // The same code again passes the request rules and is refused by the Action.
    $this->postJson($url, ['mode' => 'shared', 'code' => 'early2026'], apiHeaders($secret))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');

    // Beyond the Action's 32 characters the request rules already say no.
    $this->postJson($url, ['mode' => 'shared', 'code' => str_repeat('A', 33)], apiHeaders($secret))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');

    expect(CouponCode::withoutBrandScope()->count())->toBe(1);
});

it('lists the redemptions of a coupon, filtered by state', function (): void {
    [, $secret] = couponApiFixture();
    $coupon = couponApiCoupon();
    $code = CouponCode::factory()->create(['coupon_id' => $coupon->getKey(), 'code' => 'EARLY2026', 'owner_user_id' => null]);
    $spent = CouponRedemption::factory()->create([
        'coupon_id' => $coupon->getKey(), 'coupon_code_id' => $code->getKey(), 'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Spent, 'spent_at' => now(),
    ]);
    CouponRedemption::factory()->create([
        'coupon_id' => $coupon->getKey(), 'coupon_code_id' => $code->getKey(), 'payer_user_id' => (string) Str::ulid(),
        'state' => CouponRedemptionState::Released, 'released_at' => now(), 'released_reason' => 'payment_window_expired',
    ]);
    $url = apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/redemptions");

    $this->getJson($url, apiHeaders($secret))->assertOk()->assertJsonCount(2, 'data');
    $this->getJson($url.'?state=spent', apiHeaders($secret))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $spent->getKey())
        ->assertJsonPath('data.0.couponCodeId', $code->getKey());

    $this->getJson(apiUrl('brands/sxlan/coupons'), apiHeaders($secret))->assertJsonPath('data.0.uses', 1);
});

it('refuses a token without the coupon permission', function (): void {
    [, $secret] = couponApiFixture(['commerce.view-orders']);
    $coupon = couponApiCoupon();

    $this->getJson(apiUrl('brands/sxlan/coupons'), apiHeaders($secret))
        ->assertStatus(403)->assertJsonPath('code', 'forbidden');
    $this->postJson(apiUrl('brands/sxlan/coupons'), couponApiBody(), apiHeaders($secret))->assertStatus(403);
    $this->postJson(apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/disable"), [], apiHeaders($secret))->assertStatus(403);

    expect(Coupon::withoutBrandScope()->count())->toBe(1)
        ->and($coupon->refresh()->disabled_at)->toBeNull();
});

it('answers 404 for a coupon of another brand', function (): void {
    [$brand, $secret] = couponApiFixture();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $foreign = couponApiCoupon();
    app(BrandContext::class)->set($brand);
    $base = "brands/sxlan/coupons/{$foreign->getKey()}";

    $this->putJson(apiUrl($base), couponApiBody(), apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("{$base}/disable"), [], apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("{$base}/codes"), ['mode' => 'generate', 'count' => 1], apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl("{$base}/redemptions"), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/sxlan/coupons'), apiHeaders($secret))->assertJsonCount(0, 'data');

    expect($foreign->refresh()->disabled_at)->toBeNull()
        ->and(CouponCode::withoutBrandScope()->count())->toBe(0);
});

it('persists nothing on a dry run and queues no notice', function (): void {
    [$brand, $secret] = couponApiFixture();
    // QueueFake ignores `afterCommit()`, so watch a real driver's pushes:
    // the dry run's rollback must drop the deferred dispatch.
    config(['queue.default' => 'database']);
    $queued = [];
    EventFacade::listen(JobQueued::class, function (JobQueued $event) use (&$queued): void {
        $queued[] = $event->job;
    });
    $coupon = couponApiCoupon();
    $member = User::factory()->create();
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $member->getKey()]);
    $personal = ['mode' => 'personal', 'userIds' => [$member->getKey()], 'notify' => true];

    $this->postJson(apiUrl('brands/sxlan/coupons?dryRun=true'), couponApiBody(['name' => 'Dry']), apiHeaders($secret))
        ->assertStatus(201)->assertHeader('Konventix-Dry-Run', 'true');
    $this->postJson(apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/codes?dryRun=true"), $personal, apiHeaders($secret))
        ->assertStatus(201)->assertHeader('Konventix-Dry-Run', 'true')
        ->assertJsonPath('data.queued', 1);
    $this->postJson(apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/disable?dryRun=true"), [], apiHeaders($secret))
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true');

    expect(Coupon::withoutBrandScope()->count())->toBe(1)
        ->and(CouponCode::withoutBrandScope()->count())->toBe(0)
        ->and($coupon->refresh()->disabled_at)->toBeNull()
        ->and($queued)->toBe([]);

    // Control: the same request without `dryRun` does queue the job.
    $this->postJson(apiUrl("brands/sxlan/coupons/{$coupon->getKey()}/codes"), $personal, apiHeaders($secret))->assertStatus(201);
    expect($queued)->toHaveCount(1);
});

it('marks the coupon write Actions dry-run safe', function (): void {
    foreach ([SaveCoupon::class, DisableCoupon::class, AddSharedCouponCode::class, GenerateCouponCodes::class, IssuePersonalCouponCodes::class] as $action) {
        expect($action)->toImplement(DryRunSafe::class);
    }
});
