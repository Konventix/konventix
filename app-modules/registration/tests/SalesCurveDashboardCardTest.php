<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\ConfirmedTicketsQuery;
use Konventix\Registration\Tests\Fixtures\FixedEventTimeline;

/**
 * Registration's "Verkaufskurve" card (#514, step-2 addendum §4): for one
 * picked brand, the cumulative confirmed units of its next event and of the
 * event before it, by days before the start day (0 = start day) in the
 * brand's zone. The clock stands at 2026-10-17 12:00 UTC; the next event
 * starts on 24 October (Berlin), the previous one started on 10 April.
 */
function salesCurveCardUrl(): string
{
    return 'http://admin.dash-curve.test/admin/dashboard/registration/sales-curve';
}

/** A registration of `$type` with `$status`, confirmed at a UTC wall clock; the caller has set the brand context. */
function salesCurveCardSale(RegistrationType $type, string $at, int $quantity = 1, RegistrationStatus $status = RegistrationStatus::Confirmed): Registration
{
    return Registration::factory()->forType($type)->quantity($quantity)->create([
        'status' => $status,
        'confirmed_at' => CarbonImmutable::parse($at, 'UTC'),
    ]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'curve-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'curve-b', 'name' => 'Brand B']);
    BrandMailSettings::factory()->create(['brand_id' => $this->a->getKey(), 'timezone' => 'Europe/Berlin']);
    $this->next = FixedEventTimeline::event($this->a, 'Kon 2026', '2026-10-24 08:00:00', '2026-10-25 16:00:00');
    $this->previous = FixedEventTimeline::event($this->a, 'Kon Spring 2026', '2026-04-10 08:00:00', '2026-04-11 16:00:00');
    $this->nextB = FixedEventTimeline::event($this->b, 'B Kon 2026', '2026-11-07 08:00:00', '2026-11-08 16:00:00');
    app()->instance(EventTimeline::class, new FixedEventTimeline(
        next: [$this->a->getKey() => $this->next, $this->b->getKey() => $this->nextB],
        previous: [$this->next->id => $this->previous],
    ));
});

it('offers the card and answers its figures only to a reader of registrations', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dash-curve.test');

    $this->actingAs($reader)->get('http://admin.dash-curve.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'registration.sales-curve'
                && $card['zone'] === 'trends'
                && $card['component'] === 'registration/dashboard/SalesCurveCard'
                && $card['url'] === '/admin/dashboard/registration/sales-curve',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-curve.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'registration.sales-curve')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, salesCurveCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])->assertOk();
    dashboardCardResponse($other, salesCurveCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])->assertForbidden();
    assertAuthorizationDeniedLogged(ConfirmedTicketsQuery::class);
});

it('draws the next and the previous event by days before start, in the brand\'s zone', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');

    $this->withBrand($this->a);
    $nextType = RegistrationType::factory()->forEvent($this->next->id)->create();
    salesCurveCardSale($nextType, '2026-10-10 12:00:00', quantity: 2); // day 14
    salesCurveCardSale($nextType, '2026-10-16 21:30:00');               // 23:30 on 16 October in Berlin: day 8
    salesCurveCardSale($nextType, '2026-10-16 22:30:00');               // 00:30 on 17 October in Berlin: day 7 (today)
    salesCurveCardSale($nextType, '2026-10-12 10:00:00', status: RegistrationStatus::Cancelled);
    Registration::factory()->forType($nextType)->create(['status' => RegistrationStatus::Submitted]);
    $previousType = RegistrationType::factory()->forEvent($this->previous->id)->create();
    salesCurveCardSale($previousType, '2026-03-27 10:00:00', quantity: 3); // day 14
    salesCurveCardSale($previousType, '2026-04-09 22:30:00');              // 00:30 on 10 April in Berlin: day 0
    salesCurveCardSale($previousType, '2026-04-11 10:00:00');              // after the start: counted on day 0

    $json = dashboardCardResponse($reader, salesCurveCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['brandPicked'])->toBeTrue()
        ->and($json['timezone'])->toBe('Europe/Berlin')
        ->and($json['days'])->toBe(range(14, 0))
        ->and($json['next']['eventId'])->toBe($this->next->id)
        ->and($json['next']['eventName'])->toBe('Kon 2026')
        ->and($json['next']['cumulative'])->toBe([2, 2, 2, 2, 2, 2, 3, 4])
        ->and($json['next']['total'])->toBe(4)
        ->and($json['previous']['eventName'])->toBe('Kon Spring 2026')
        ->and($json['previous']['cumulative'])->toBe([3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 3, 5])
        ->and($json['previous']['total'])->toBe(5);
});

it('folds sales earlier than a year before the start into the first day', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');

    $this->withBrand($this->a);
    $previousType = RegistrationType::factory()->forEvent($this->previous->id)->create();
    salesCurveCardSale($previousType, '2025-01-10 10:00:00', quantity: 2); // 455 days before 10 April 2026

    $json = dashboardCardResponse($reader, salesCurveCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['days'])->toHaveCount(366)
        ->and($json['days'][0])->toBe(365)
        ->and($json['previous']['cumulative'][0])->toBe(2)
        ->and($json['previous']['total'])->toBe(2)
        ->and($json['next']['cumulative'])->toHaveCount(359)
        ->and($json['next']['total'])->toBe(0);
});

it('asks for one brand when all brands are selected', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');

    $json = dashboardCardResponse($reader, salesCurveCardUrl())->assertOk()->json();

    expect($json['brandPicked'])->toBeFalse()
        ->and($json['next'])->toBeNull()
        ->and($json['previous'])->toBeNull()
        ->and($json['days'])->toBe([]);
});

it('keeps a brand user to the curve of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-curve.test');
    $user = brandConsoleUser($this->b, ['platform.access-admin', 'registration.view-registrations']);
    $this->withBrand($this->a);
    salesCurveCardSale(RegistrationType::factory()->forEvent($this->next->id)->create(), '2026-10-10 12:00:00');

    $json = dashboardCardResponse($user, salesCurveCardUrl())->assertOk()->json();

    expect($json['brandPicked'])->toBeTrue()
        ->and($json['next']['eventId'])->toBe($this->nextB->id)
        ->and($json['next']['total'])->toBe(0)
        ->and($json['previous'])->toBeNull();
});

it('says there is no upcoming event when the brand has none', function (): void {
    app()->instance(EventTimeline::class, new FixedEventTimeline);
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');

    $json = dashboardCardResponse($reader, salesCurveCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['brandPicked'])->toBeTrue()
        ->and($json['next'])->toBeNull()
        ->and($json['days'])->toBe([]);
});

it('caches the curve for five minutes', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    $this->withBrand($this->a);
    $type = RegistrationType::factory()->forEvent($this->next->id)->create();
    salesCurveCardSale($type, '2026-10-16 10:00:00');

    expect(dashboardCardResponse($reader, salesCurveCardUrl(), $pick)->json('next.total'))->toBe(1);

    $this->withBrand($this->a);
    salesCurveCardSale($type, '2026-10-17 10:00:00');

    expect(dashboardCardResponse($reader, salesCurveCardUrl(), $pick)->json('next.total'))->toBe(1);

    $this->travel(301)->seconds();

    expect(dashboardCardResponse($reader, salesCurveCardUrl(), $pick)->json('next.total'))->toBe(2);
});

it('counts down to the start at the brand\'s midnight although the curve is cached', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-curve.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];

    // 23:58 on 17 October in Berlin (UTC+2): seven days to the 24th.
    $this->travelTo(CarbonImmutable::parse('2026-10-17 21:58:00', 'UTC'));
    expect(dashboardCardResponse($reader, salesCurveCardUrl(), $pick)->json('days.0'))->toBe(7);

    // 00:01 on the 18th: three minutes later, inside the five-minute cache.
    $this->travelTo(CarbonImmutable::parse('2026-10-17 22:01:00', 'UTC'));
    expect(dashboardCardResponse($reader, salesCurveCardUrl(), $pick)->json('days.0'))->toBe(6);
});
