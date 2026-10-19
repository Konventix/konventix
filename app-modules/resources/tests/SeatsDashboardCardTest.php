<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Tests\Fixtures\FixedEventTimeline;

/**
 * Resources' "Seats of the next event" card (#524, addendum §4): per selected
 * brand its next event (EventTimeline, fixed here) with the places of its
 * published plans booked / held / free, the blocked ones named apart, and the
 * seats still without a place as a figure that links to the unplaced page.
 * Live, never cached. The clock stands at 2026-10-17 12:00 UTC.
 */
function seatsCardUrl(): string
{
    return 'http://admin.dash-seats.test/admin/dashboard/resources/seats';
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-17 12:00:00', 'UTC'));
    $this->a = Brand::factory()->create(['slug' => 'seats-a', 'name' => 'Brand A']);
    $this->b = Brand::factory()->create(['slug' => 'seats-b', 'name' => 'Brand B']);
    $this->activateModule('resources', $this->a);
    $this->activateModule('resources', $this->b);
    $this->nextA = FixedEventTimeline::event($this->a, 'Kon A 2026', '2026-10-24 08:00:00', '2026-10-25 16:00:00');
    $this->nextB = FixedEventTimeline::event($this->b, 'Kon B 2026', '2026-10-16 08:00:00', '2026-10-18 16:00:00', running: true);
    seatingEventWindow($this->a, 'Kon A 2026', $this->nextA->id);
    seatingEventWindow($this->b, 'Kon B 2026', $this->nextB->id);
    app()->instance(EventTimeline::class, new FixedEventTimeline(next: [
        $this->a->getKey() => $this->nextA,
        $this->b->getKey() => $this->nextB,
    ]));
});

it('offers the card as live and answers its figures only to a reader of resources', function (): void {
    Log::spy();
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');
    [, $other] = dashboardConsoleOperator([], 'admin.dash-seats.test');

    $this->actingAs($reader)->get('http://admin.dash-seats.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => collect($cards)->contains(
            fn (array $card): bool => $card['key'] === 'resources.seats'
                && $card['zone'] === 'next-event'
                && $card['live'] === true
                && $card['component'] === 'resources/dashboard/SeatsCard'
                && $card['url'] === '/admin/dashboard/resources/seats',
        )));
    app()->forgetScopedInstances();

    $this->actingAs($other)->get('http://admin.dash-seats.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cards', fn ($cards): bool => ! collect($cards)->contains('key', 'resources.seats')));
    app()->forgetScopedInstances();

    dashboardCardResponse($reader, seatsCardUrl())->assertOk();
    dashboardCardResponse($other, seatsCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(EventPlanSeatsQuery::class);
});

it('refuses a person without the capability even when no brand has a next event', function (): void {
    app()->instance(EventTimeline::class, new FixedEventTimeline);
    Log::spy();
    [, $other] = dashboardConsoleOperator([], 'admin.dash-seats.test');

    dashboardCardResponse($other, seatsCardUrl())->assertForbidden();
    assertAuthorizationDeniedLogged(EventPlanSeatsQuery::class);
});

it('counts the next event\'s places booked, held, free and blocked, and its seats still without a place', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');

    $this->withBrand($this->a);
    $type = ResourceType::factory()->forEvent($this->nextA->id)->create();
    $hall = seatingPublishedPlan($this->nextA->id, $type, 6);
    $window = seatingWindow($this->nextA->id);
    seatingOccupy($hall['places'][0]);
    seatingOccupy($hall['places'][1]);
    seatingHold($hall['places'][2], $window);
    $hall['places'][3]->forceFill(['blocked' => true])->save();
    // A group of two holding one seat: booked on place 4, one seat still open.
    $partial = seatingClaim($this->nextA->id, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    seatingBooking($hall['places'][4], $window, $partial->registration_id, $partial);
    // Three seats nobody has placed yet; a released claim and another event's claim do not count.
    seatingClaim($this->nextA->id, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 3);
    seatingClaim($this->nextA->id, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 2, ClaimState::Released);
    $otherEvent = seatingEventWindow($this->a, 'Old');
    seatingClaim($otherEvent, (string) Str::ulid(), (string) Str::ulid(), [$type->id], 5);
    // A second published plan of the same event is summed in; an unpublished one is not.
    $annex = seatingPublishedPlan($this->nextA->id, $type, 2);
    $annex['plan']->forceFill(['name' => 'Annex'])->save();
    seatingPublishedPlan($this->nextA->id, $type, 4, published: false);

    $json = dashboardCardResponse($reader, seatsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['events'])->toHaveCount(1)
        ->and($json['events'][0])->toBe([
            'brandId' => $this->a->getKey(),
            'brandName' => 'Brand A',
            'eventId' => $this->nextA->id,
            'eventName' => 'Kon A 2026',
            'running' => false,
            'places' => 8,
            'booked' => 3,
            'held' => 1,
            'blocked' => 1,
            'free' => 3,
            'unplaced' => 4,
            'unplacedUrl' => "/admin/events/{$this->nextA->id}/seating/unplaced",
        ]);
});

it('shows no unplaced seats when every claim has its place', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');
    $this->withBrand($this->a);
    $type = ResourceType::factory()->forEvent($this->nextA->id)->create();
    $hall = seatingPublishedPlan($this->nextA->id, $type, 2);
    seatingOccupy($hall['places'][0]);

    $json = dashboardCardResponse($reader, seatsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])
        ->assertOk()
        ->json();

    expect($json['events'][0]['unplaced'])->toBe(0)
        ->and($json['events'][0]['booked'])->toBe(1)
        ->and($json['events'][0]['free'])->toBe(1);
});

it('gives a brand whose next event has no published plan no row', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');
    $this->withBrand($this->a);
    $type = ResourceType::factory()->forEvent($this->nextA->id)->create();
    seatingPublishedPlan($this->nextA->id, $type, 3, published: false);

    expect(dashboardCardResponse($reader, seatsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->a->getKey()])->assertOk()->json('events'))->toBe([])
        ->and(dashboardCardResponse($reader, seatsCardUrl(), [ConsoleSelection::SESSION_BRAND => $this->b->getKey()])->assertOk()->json('events'))->toBe([]);
});

it('keeps a brand user to the next event of the brand they work in', function (): void {
    dashboardConsoleOperator([], 'admin.dash-seats.test');
    $user = brandConsoleUser($this->a, ['platform.access-admin', 'resources.view-resources']);
    $this->withBrand($this->a);
    seatingPublishedPlan($this->nextA->id, ResourceType::factory()->forEvent($this->nextA->id)->create(), 2);
    $this->withBrand($this->b);
    seatingPublishedPlan($this->nextB->id, ResourceType::factory()->forEvent($this->nextB->id)->create(), 2);

    $json = dashboardCardResponse($user, seatsCardUrl())->assertOk()->json();

    expect(collect($json['events'])->pluck('brandId')->all())->toBe([$this->a->getKey()]);
});

it('shows one row per brand for all brands, the running flag included', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');
    $c = Brand::factory()->create(['slug' => 'seats-c', 'name' => 'Brand C']);
    $this->activateModule('resources', $c);
    $this->withBrand($this->a);
    seatingPublishedPlan($this->nextA->id, ResourceType::factory()->forEvent($this->nextA->id)->create(), 2);
    $this->withBrand($this->b);
    $hallB = seatingPublishedPlan($this->nextB->id, ResourceType::factory()->forEvent($this->nextB->id)->create(), 3);
    seatingOccupy($hallB['places'][0]);

    $events = collect(dashboardCardResponse($reader, seatsCardUrl())->assertOk()->json('events'))->keyBy('brandId');

    expect($events->keys()->sort()->values()->all())->toBe(collect([$this->a->getKey(), $this->b->getKey()])->sort()->values()->all())
        ->and($events[$this->a->getKey()]['running'])->toBeFalse()
        ->and($events[$this->b->getKey()]['running'])->toBeTrue()
        ->and($events[$this->b->getKey()]['brandName'])->toBe('Brand B')
        ->and($events[$this->b->getKey()]['booked'])->toBe(1)
        ->and($events[$this->b->getKey()]['free'])->toBe(2);
});

it('answers no rows when no selected brand has a next event', function (): void {
    app()->instance(EventTimeline::class, new FixedEventTimeline);
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');

    expect(dashboardCardResponse($reader, seatsCardUrl())->assertOk()->json('events'))->toBe([]);
});

it('reads live, without the trends cache', function (): void {
    [, $reader] = dashboardConsoleOperator(['resources.view-resources'], 'admin.dash-seats.test');
    $pick = [ConsoleSelection::SESSION_BRAND => $this->a->getKey()];
    $this->withBrand($this->a);
    $hall = seatingPublishedPlan($this->nextA->id, ResourceType::factory()->forEvent($this->nextA->id)->create(), 3);

    expect(dashboardCardResponse($reader, seatsCardUrl(), $pick)->json('events.0.booked'))->toBe(0);

    $this->withBrand($this->a);
    seatingOccupy($hall['places'][0]);

    expect(dashboardCardResponse($reader, seatsCardUrl(), $pick)->json('events.0.booked'))->toBe(1);
});
