<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Models\Event;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;

/**
 * Event's "Next event" dashboard card (#525, addendum §4): per selected brand
 * its next event — the real `EventsTimeline` over real rows — with start and
 * end in the brand's zone and either "running" or the calendar days to the
 * start in that zone. Live, never cached. The clock stands at 2026-10-17
 * 12:00 UTC; Berlin is UTC+2 until 25 October, Auckland UTC+13.
 * Helpers are prefixed `nextEventCard` (Pest helpers are process-global).
 */
function nextEventCardUrl(): string
{
    return 'http://admin.dash-event.test/admin/dashboard/event/next';
}

/**
 * Binds a zone per brand id, whatever Messaging would answer.
 *
 * @param  array<string, string>  $zones
 */
function nextEventCardZones(array $zones): void
{
    app()->instance(BrandTimezones::class, new readonly class($zones) implements BrandTimezones
    {
        /** @param array<string, string> $zones */
        public function __construct(private array $zones) {}

        public function for(string $brandId): string
        {
            return $this->zones[$brandId] ?? 'UTC';
        }
    });
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'event-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'event-b', 'name' => 'Brand B']);
    nextEventCardZones([$this->a->getKey() => 'Europe/Berlin', $this->b->getKey() => 'Pacific/Auckland']);
});

it('offers the card as live and answers it only to a reader of events', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dash-event.test');

    $this->actingAs($reader)->get('http://admin.dash-event.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'event.next'
                && $card['zone'] === 'next-event'
                && $card['live'] === true
                && $card['component'] === 'event/dashboard/NextEventCard'
                && $card['url'] === '/admin/dashboard/event/next',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-event.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'event.next')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, nextEventCardUrl())->assertOk();
    dashboardCardResponse($other, nextEventCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(EventsAdminQuery::class);
});

it('refuses a person without the capability even when no brand has an upcoming event', function (): void {
    Log::spy();
    [, $other] = dashboardConsoleOperator([], 'admin.dash-event.test');

    dashboardCardResponse($other, nextEventCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(EventsAdminQuery::class);
});

it('names the next event with start and end in the brand\'s zone and the days to the start', function (): void {
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');
    $this->withBrand($this->a);
    // Wall clock in the event's own zone: 08:00 Berlin on 24 Oct is UTC+2,
    // the end on 25 Oct 16:00 is already UTC+1 (clocks go back that night).
    $next = Event::factory()->published()->create([
        'name' => 'Kon A 2026',
        'starts_at' => '2026-10-24 08:00:00',
        'ends_at' => '2026-10-25 16:00:00',
        'timezone' => 'Europe/Berlin',
    ]);
    // Later, and not published: neither is the next event.
    Event::factory()->published()->create(['starts_at' => '2026-12-01 08:00:00', 'ends_at' => '2026-12-02 08:00:00', 'timezone' => 'Europe/Berlin']);
    Event::factory()->create(['starts_at' => '2026-10-20 08:00:00', 'ends_at' => '2026-10-21 08:00:00', 'timezone' => 'Europe/Berlin']);

    $json = dashboardCardResponse($reader, nextEventCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['events'])->toHaveCount(1)
        ->and($json['events'][0])->toBe([
            'brandId' => $this->a->getKey(),
            'brandName' => 'Brand A',
            'eventId' => $next->id,
            'eventName' => 'Kon A 2026',
            'running' => false,
            'startsAt' => '2026-10-24T08:00:00+02:00',
            'endsAt' => '2026-10-25T16:00:00+01:00',
            'timezone' => 'Europe/Berlin',
            'daysToStart' => 7,
            'url' => "/admin/events/{$next->id}",
        ]);
});

it('counts the days in the brand\'s zone, so the same instant is day 0 where it is already the start day', function (): void {
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');
    $this->withBrand($this->b);
    // 09:00 on 18 Oct in Berlin = 07:00 UTC = 20:00 on 18 Oct in Auckland,
    // where "now" (12:00 UTC on 17 Oct) is 01:00 on 18 Oct already.
    Event::factory()->published()->create([
        'name' => 'Kon B 2026',
        'starts_at' => '2026-10-18 09:00:00',
        'ends_at' => '2026-10-19 09:00:00',
        'timezone' => 'Europe/Berlin',
    ]);

    $json = dashboardCardResponse($reader, nextEventCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->b->getKey()])
        ->assertOk()
        ->json();

    expect($json['events'][0]['daysToStart'])->toBe(0)
        ->and($json['events'][0]['startsAt'])->toBe('2026-10-18T20:00:00+13:00')
        ->and($json['events'][0]['timezone'])->toBe('Pacific/Auckland');

    nextEventCardZones([$this->b->getKey() => 'Europe/Berlin']);
    app()->forgetScopedInstances();

    expect(dashboardCardResponse($reader, nextEventCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->b->getKey()])->json('events.0.daysToStart'))->toBe(1);
});

it('says a running event runs instead of counting days', function (): void {
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');
    $this->withBrand($this->a);
    Event::factory()->running()->create([
        'name' => 'Kon A Live',
        'starts_at' => '2026-10-16 08:00:00',
        'ends_at' => '2026-10-18 16:00:00',
        'timezone' => 'Europe/Berlin',
    ]);

    $json = dashboardCardResponse($reader, nextEventCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['events'][0]['running'])->toBeTrue()
        ->and($json['events'][0]['daysToStart'])->toBeNull();
});

it('keeps a brand user to the next event of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-event.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'event.view-events']);
    $this->withBrand($this->a);
    Event::factory()->published()->create(['name' => 'Kon A 2026', 'starts_at' => '2026-10-24 08:00:00', 'ends_at' => '2026-10-25 16:00:00', 'timezone' => 'Europe/Berlin']);
    $this->withBrand($this->b);
    Event::factory()->published()->create(['name' => 'Kon B 2026', 'starts_at' => '2026-10-24 08:00:00', 'ends_at' => '2026-10-25 16:00:00', 'timezone' => 'Europe/Berlin']);

    $json = dashboardCardResponse($user, nextEventCardUrl())->assertOk()->json();

    expect(collect($json['events'])->pluck('brandId')->all())->toBe([$this->a->getKey()]);
});

it('shows one row per brand for all brands, none for a brand without an upcoming event', function (): void {
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');
    $c = Brand::factory()->create(['slug' => 'event-c', 'name' => 'Brand C']);
    $this->withBrand($this->a);
    Event::factory()->published()->create(['name' => 'Kon A 2026', 'starts_at' => '2026-10-24 08:00:00', 'ends_at' => '2026-10-25 16:00:00', 'timezone' => 'Europe/Berlin']);
    $this->withBrand($this->b);
    Event::factory()->published()->create(['name' => 'Kon B 2026', 'starts_at' => '2026-11-07 08:00:00', 'ends_at' => '2026-11-08 16:00:00', 'timezone' => 'Europe/Berlin']);
    $this->withBrand($c);
    Event::factory()->concluded()->create(['starts_at' => '2026-09-01 08:00:00', 'ends_at' => '2026-09-02 08:00:00', 'timezone' => 'Europe/Berlin']);

    $events = collect(dashboardCardResponse($reader, nextEventCardUrl())->assertOk()->json('events'))->keyBy('brandId');

    expect($events->keys()->all())->toContain($this->a->getKey(), $this->b->getKey())
        ->and($events->keys()->all())->not->toContain($c->getKey())
        ->and($events[$this->a->getKey()]['eventName'])->toBe('Kon A 2026')
        ->and($events[$this->b->getKey()]['brandName'])->toBe('Brand B');
});

it('answers no rows when no selected brand has an upcoming event', function (): void {
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');

    expect(dashboardCardResponse($reader, nextEventCardUrl())->assertOk()->json('events'))->toBe([]);
});

it('reads live, without the trends cache', function (): void {
    [, $reader] = dashboardConsoleOperator(['event.view-events'], 'admin.dash-event.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    $this->withBrand($this->a);
    Event::factory()->published()->create(['name' => 'Kon A 2026', 'starts_at' => '2026-10-24 08:00:00', 'ends_at' => '2026-10-25 16:00:00', 'timezone' => 'Europe/Berlin']);

    expect(dashboardCardResponse($reader, nextEventCardUrl(), $pick)->json('events.0.eventName'))->toBe('Kon A 2026');

    $this->withBrand($this->a);
    Event::factory()->published()->create(['name' => 'Kon A Sooner', 'starts_at' => '2026-10-20 08:00:00', 'ends_at' => '2026-10-21 16:00:00', 'timezone' => 'Europe/Berlin']);

    expect(dashboardCardResponse($reader, nextEventCardUrl(), $pick)->json('events.0.eventName'))->toBe('Kon A Sooner');
});
