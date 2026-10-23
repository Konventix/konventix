<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\TicketAvailabilityQuery;
use Konventix\Registration\Tests\Fixtures\FixedEventTimeline;

/**
 * Registration's "Tickets der nächsten Veranstaltung" card (#514, step-2
 * addendum §4): per selected brand its next event (EventTimeline, fixed
 * here), every ticket type sold against its tightest quota the way the event
 * desk's stats card reads it, live. The clock stands at 2026-10-17 12:00 UTC.
 */
function ticketsCardUrl(): string
{
    return 'http://admin.dash-tickets.test/admin/dashboard/registration/tickets';
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'tickets-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'tickets-b', 'name' => 'Brand B']);
    $this->nextA = FixedEventTimeline::event($this->a, 'Kon A 2026', '2026-10-24 08:00:00', '2026-10-25 16:00:00');
    $this->nextB = FixedEventTimeline::event($this->b, 'Kon B 2026', '2026-10-16 08:00:00', '2026-10-18 16:00:00', running: true);
    app()->instance(EventTimeline::class, new FixedEventTimeline(next: [
        $this->a->getKey() => $this->nextA,
        $this->b->getKey() => $this->nextB,
    ]));
});

it('offers the card as live and answers its figures only to a reader of registrations', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-tickets.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dash-tickets.test');

    $this->actingAs($reader)->get('http://admin.dash-tickets.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'registration.tickets'
                && $card['zone'] === 'next-event'
                && $card['live'] === true
                && $card['component'] === 'registration/dashboard/TicketsCard'
                && $card['url'] === '/admin/dashboard/registration/tickets',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-tickets.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'registration.tickets')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, ticketsCardUrl())->assertOk();
    dashboardCardResponse($other, ticketsCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(TicketAvailabilityQuery::class);
});

it('lists each ticket type of the brand\'s next event, sold against its tightest quota', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-tickets.test');

    $this->withBrand($this->a);
    $hall = Quota::factory()->withCapacity(100)->consumed(4)->create();
    $tier = Quota::factory()->withCapacity(10)->consumed(4)->create();
    $standard = RegistrationType::factory()->forEvent($this->nextA->id)->create(['name' => 'Standard']);
    $standard->quotas()->attach([$hall->id, $tier->id]);
    $crew = RegistrationType::factory()->forEvent($this->nextA->id)->create(['name' => 'Crew']);
    Registration::factory()->forType($standard)->quantity(2)->create(['status' => RegistrationStatus::Confirmed, 'confirmed_at' => now()]);
    Registration::factory()->forType($standard)->create(['status' => RegistrationStatus::Submitted]);
    Registration::factory()->forType($standard)->create(['status' => RegistrationStatus::Approved]);
    Registration::factory()->forType($standard)->create(['status' => RegistrationStatus::Cancelled]);
    Registration::factory()->forType($crew)->create(['status' => RegistrationStatus::Confirmed, 'confirmed_at' => now()]);
    // Another event of the same brand is not its next event.
    $older = RegistrationType::factory()->forEvent((string) Str::ulid())->create(['name' => 'Old']);
    Registration::factory()->forType($older)->create(['status' => RegistrationStatus::Confirmed, 'confirmed_at' => now()]);

    $json = dashboardCardResponse($reader, ticketsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();
    $types = collect($json['events'][0]['types'])->keyBy('name');

    expect($json['events'])->toHaveCount(1)
        ->and($json['events'][0])->toMatchArray([
            'brandId' => $this->a->getKey(),
            'brandName' => 'Brand A',
            'eventId' => $this->nextA->id,
            'eventName' => 'Kon A 2026',
            'running' => false,
        ])
        ->and($types->keys()->sort()->values()->all())->toBe(['Crew', 'Standard'])
        ->and($types['Standard'])->toBe(['id' => $standard->id, 'name' => 'Standard', 'sold' => 4, 'capacity' => 10, 'row' => null])
        ->and($types['Crew'])->toBe(['id' => $crew->id, 'name' => 'Crew', 'sold' => 1, 'capacity' => null, 'row' => null]);
});

it('keeps a brand user to the next event of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-tickets.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'registration.view-registrations']);
    $this->withBrand($this->b);
    $typeB = RegistrationType::factory()->forEvent($this->nextB->id)->create(['name' => 'B Standard']);
    Registration::factory()->forType($typeB)->create(['status' => RegistrationStatus::Confirmed, 'confirmed_at' => now()]);

    $json = dashboardCardResponse($user, ticketsCardUrl())->assertOk()->json();

    expect(collect($json['events'])->pluck('brandId')->all())->toBe([$this->a->getKey()])
        ->and($json['events'][0]['types'])->toBe([]);
});

it('shows one row per brand for all brands, none for a brand without a next event', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-tickets.test');
    $c = Brand::factory()->create(['slug' => 'tickets-c', 'name' => 'Brand C']);

    $this->withBrand($this->a);
    $typeA = RegistrationType::factory()->forEvent($this->nextA->id)->create(['name' => 'A Standard']);
    Registration::factory()->forType($typeA)->create(['status' => RegistrationStatus::Submitted]);
    $this->withBrand($this->b);
    $typeB = RegistrationType::factory()->forEvent($this->nextB->id)->create(['name' => 'B Standard']);
    Registration::factory()->forType($typeB)->quantity(3)->create(['status' => RegistrationStatus::Confirmed, 'confirmed_at' => now()]);

    $events = collect(dashboardCardResponse($reader, ticketsCardUrl())->assertOk()->json('events'))->keyBy('brandId');

    expect($events->keys()->all())->toContain($this->a->getKey(), $this->b->getKey())
        ->and($events->keys()->all())->not->toContain($c->getKey())
        ->and($events[$this->a->getKey()]['types'][0]['sold'])->toBe(1)
        ->and($events[$this->b->getKey()]['brandName'])->toBe('Brand B')
        ->and($events[$this->b->getKey()]['running'])->toBeTrue()
        ->and($events[$this->b->getKey()]['types'][0]['sold'])->toBe(3);
});

it('answers no rows when no selected brand has a next event', function (): void {
    app()->instance(EventTimeline::class, new FixedEventTimeline);
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-tickets.test');

    expect(dashboardCardResponse($reader, ticketsCardUrl())->assertOk()->json('events'))->toBe([]);
});

it('reads live, without the trends cache', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-tickets.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];

    $this->withBrand($this->a);
    $type = RegistrationType::factory()->forEvent($this->nextA->id)->create();
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Submitted]);

    expect(dashboardCardResponse($reader, ticketsCardUrl(), $pick)->json('events.0.types.0.sold'))->toBe(1);

    $this->withBrand($this->a);
    Registration::factory()->forType($type)->create(['status' => RegistrationStatus::Submitted]);

    expect(dashboardCardResponse($reader, ticketsCardUrl(), $pick)->json('events.0.types.0.sold'))->toBe(2);
});

it('gives a row ticket type its rows, people and seats, the bar counting seats (#611)', function (): void {
    [, $reader] = dashboardConsoleOperator(['registration.view-registrations'], 'admin.dash-tickets.test');

    $this->withBrand($this->a);
    $hall = Quota::factory()->withCapacity(40)->consumed(10)->create();
    $rows = RegistrationType::factory()->forEvent($this->nextA->id)->rowTicket(admissions: 6, min: 6, max: 10)->create(['name' => 'Clan row']);
    $rows->quotas()->attach($hall);
    Registration::factory()->forType($rows)->quotaUnits(10)->create(['status' => RegistrationStatus::Confirmed, 'confirmed_at' => now()]);

    $json = dashboardCardResponse($reader, ticketsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect(collect($json['events'][0]['types'])->firstWhere('name', 'Clan row'))->toBe([
        'id' => $rows->id,
        'name' => 'Clan row',
        'sold' => 10,
        'capacity' => 40,
        'row' => ['rows' => 1, 'people' => 6, 'seats' => 10],
    ]);
});
