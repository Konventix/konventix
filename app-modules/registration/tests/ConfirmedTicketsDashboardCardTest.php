<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\ConfirmedTicketsQuery;

/**
 * Registration's "Bestätigte Tickets" card (#514, step-2 addendum §4):
 * confirmed units per bucket by `confirmed_at` in the dashboard's zone,
 * stacked by brand, cached five minutes. The clock stands at 2026-10-17
 * 12:00 UTC (14:00 in Berlin); the 30-day period starts 18 September.
 */
function confirmedTicketsCardUrl(string $query = ''): string
{
    return 'http://admin.dash-confirmed.test/admin/dashboard/registration/confirmed'.($query === '' ? '' : '?'.$query);
}

/** A registration of `$type` confirmed at a UTC wall clock; the caller has set the brand context. */
function confirmedTicketsCardSale(RegistrationType $type, string $at, int $quantity = 1, RegistrationStatus $status = RegistrationStatus::Confirmed): Registration
{
    $instant = CarbonImmutable::parse($at, 'UTC');

    return Registration::factory()->forType($type)->quantity($quantity)->create([
        'status' => $status,
        'confirmed_at' => $instant,
        'cancelled_at' => $status === RegistrationStatus::Cancelled ? $instant->addHour() : null,
    ]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'confirmed-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'confirmed-b', 'name' => 'Brand B']);
});

it('offers the card and answers its figures only to a reader of registrations', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-confirmed.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dash-confirmed.test');

    $this->actingAs($reader)->get('http://admin.dash-confirmed.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'registration.confirmed'
                && $card['zone'] === 'trends'
                && $card['live'] === false
                && $card['component'] === 'registration/dashboard/ConfirmedTicketsCard'
                && $card['url'] === '/admin/dashboard/registration/confirmed',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-confirmed.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'registration.confirmed')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, confirmedTicketsCardUrl())->assertOk();
    dashboardCardResponse($other, confirmedTicketsCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(ConfirmedTicketsQuery::class);
});

it('counts confirmed units per day in the picked brand\'s time zone, without cancelled ones', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-confirmed.test');
    BrandMailSettings::factory()->create(['brand_id' => $this->a->getKey(), 'timezone' => 'Europe/Berlin']);

    $this->withBrand($this->a);
    $type = RegistrationType::factory()->create();
    confirmedTicketsCardSale($type, '2026-10-10 22:30:00'); // 00:30 on 11 October in Berlin
    confirmedTicketsCardSale($type, '2026-10-11 08:00:00', quantity: 2);
    confirmedTicketsCardSale($type, '2026-10-09 12:00:00');
    confirmedTicketsCardSale($type, '2026-09-17 22:30:00'); // 00:30 on 18 September in Berlin: the first day
    confirmedTicketsCardSale($type, '2026-09-17 21:30:00'); // 23:30 on 17 September in Berlin: before the period
    confirmedTicketsCardSale($type, '2026-10-11 09:00:00', status: RegistrationStatus::Cancelled);
    // Reduced in place from three units to one (D-REG-15): it counts what is left.
    confirmedTicketsCardSale($type, '2026-10-12 09:00:00', quantity: 3)->forceFill(['quantity' => 1])->save();
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Submitted]);
    $this->withBrand($this->b);
    confirmedTicketsCardSale(RegistrationType::factory()->create(), '2026-10-11 09:00:00');

    $json = dashboardCardResponse($reader, confirmedTicketsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();
    $perDay = array_combine($json['buckets'], $json['series'][0]['values']);

    expect($json['timezone'])->toBe('Europe/Berlin')
        ->and($json['bucket'])->toBe('day')
        ->and($json['buckets'])->toHaveCount(30)
        ->and($json['total'])->toBe(6)
        ->and($json['series'])->toHaveCount(1)
        ->and($json['series'][0]['brandId'])->toBe($this->a->getKey())
        ->and($json['series'][0]['brandName'])->toBe('Brand A')
        ->and($perDay['2026-09-18'])->toBe(1)
        ->and($perDay['2026-10-09'])->toBe(1)
        ->and($perDay['2026-10-10'])->toBe(0)
        ->and($perDay['2026-10-11'])->toBe(3)
        ->and($perDay['2026-10-12'])->toBe(1)
        ->and($json['breakdown'])->toBe([['brandId' => $this->a->getKey(), 'brandName' => 'Brand A', 'confirmed' => 6]]);
});

it('keeps a brand user to the tickets of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-confirmed.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'registration.view-registrations']);
    $this->withBrand($this->a);
    confirmedTicketsCardSale(RegistrationType::factory()->create(), '2026-10-16 10:00:00');
    $this->withBrand($this->b);
    $typeB = RegistrationType::factory()->create();
    confirmedTicketsCardSale($typeB, '2026-10-16 10:00:00');
    confirmedTicketsCardSale($typeB, '2026-10-16 11:00:00');

    $json = dashboardCardResponse($user, confirmedTicketsCardUrl())->assertOk()->json();

    expect($json['total'])->toBe(1)
        ->and(collect($json['series'])->pluck('brandId')->all())->toBe([$this->a->getKey()]);
});

it('answers an empty period with every bucket at zero', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-confirmed.test');

    $json = dashboardCardResponse($reader, confirmedTicketsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['total'])->toBe(0)
        ->and($json['buckets'])->toHaveCount(30)
        ->and(array_values(array_unique($json['series'][0]['values'])))->toBe([0])
        ->and($json['breakdown'][0]['confirmed'])->toBe(0);
});

it('totals all brands with a breakdown per brand, in UTC when their zones differ', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-confirmed.test');
    BrandMailSettings::factory()->create(['brand_id' => $this->a->getKey(), 'timezone' => 'Europe/Berlin']);
    $this->withBrand($this->a);
    $typeA = RegistrationType::factory()->create();
    confirmedTicketsCardSale($typeA, '2026-10-15 10:00:00');
    confirmedTicketsCardSale($typeA, '2026-10-16 10:00:00', quantity: 2);
    $this->withBrand($this->b);
    confirmedTicketsCardSale(RegistrationType::factory()->create(), '2026-10-16 11:00:00');

    $json = dashboardCardResponse($reader, confirmedTicketsCardUrl())->assertOk()->json();
    $breakdown = collect($json['breakdown'])->keyBy('brandId');

    expect($json['timezone'])->toBe('UTC')
        ->and($json['total'])->toBe(4)
        ->and($breakdown[$this->a->getKey()]['confirmed'])->toBe(3)
        ->and($breakdown[$this->a->getKey()]['brandName'])->toBe('Brand A')
        ->and($breakdown[$this->b->getKey()]['confirmed'])->toBe(1)
        ->and(collect($json['series'])->pluck('brandId')->all())->toContain($this->a->getKey(), $this->b->getKey());
});

it('buckets twelve months by week', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-confirmed.test');
    $this->withBrand($this->a);
    confirmedTicketsCardSale(RegistrationType::factory()->create(), '2026-10-14 10:00:00');

    $json = dashboardCardResponse($reader, confirmedTicketsCardUrl('period=12m'), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();
    $perWeek = array_combine($json['buckets'], $json['series'][0]['values']);

    expect($json['bucket'])->toBe('week')
        ->and($json['buckets'])->toHaveCount(53)
        ->and($json['buckets'][0])->toBe('2025-10-13')
        ->and($perWeek['2026-10-12'])->toBe(1);
});

it('caches the series for five minutes', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-confirmed.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    $this->withBrand($this->a);
    $type = RegistrationType::factory()->create();
    confirmedTicketsCardSale($type, '2026-10-16 10:00:00');

    expect(dashboardCardResponse($reader, confirmedTicketsCardUrl(), $pick)->json('total'))->toBe(1);

    $this->withBrand($this->a);
    confirmedTicketsCardSale($type, '2026-10-16 11:00:00');

    expect(dashboardCardResponse($reader, confirmedTicketsCardUrl(), $pick)->json('total'))->toBe(1);

    $this->travel(301)->seconds();

    expect(dashboardCardResponse($reader, confirmedTicketsCardUrl(), $pick)->json('total'))->toBe(2);
});

it('indexes registrations by brand and confirmation time', function (): void {
    expect(Schema::hasIndex('registrations', ['brand_id', 'confirmed_at']))->toBeTrue();
});
