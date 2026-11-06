<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Models\Event;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Laravel\Pennant\Feature;

/**
 * An ended event's page shows its seat plans through Event's
 * `event.landing.after` slot: the same read-only plan the `public-seatplan`
 * block draws, under the same listing rule, and nothing while the event is
 * still ahead or running.
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();

    $this->brand = $this->withBrand();
    $this->activateModule('resources', $this->brand);
    $this->event = Event::factory()->published()->create([
        'slug' => 'kon-fest',
        'starts_at' => '2026-11-20 17:00:00',
        'ends_at' => '2026-11-22 13:00:00',
    ]);
    $this->eventId = (string) $this->event->getKey();

    seatingProjectWindow($this->eventId, (string) $this->brand->getKey(), '2026-11-20 17:00:00', '2026-11-22 13:00:00');
    seatingListPublicly($this->eventId, (string) $this->brand->getKey());

    $this->type = seatingCategory($this->eventId);
});

/**
 * The plans the page offers, or null when the slot is not on it at all.
 *
 * @return list<array<string, mixed>>|null
 */
function eventSeatplansOnPage(AssertableInertia $page): ?array
{
    $slots = collect($page->toArray()['props']['slotsAfter']);
    $entry = $slots->firstWhere('component', 'resources/EventSeatplansSection');

    return $entry === null ? null : $entry['props']['plans'];
}

/**
 * @param  Closure(?array<int, array<string, mixed>>): void  $check
 */
function assertEventSeatplans(mixed $test, Closure $check): void
{
    $test->get('/events/kon-fest')->assertOk()->assertInertia(function (AssertableInertia $page) use ($check): void {
        $check(eventSeatplansOnPage($page));
    });
}

it('shows the published plan once the event is past its end, as small props without the geometry', function (): void {
    ['plan' => $plan] = seatingPublishedPlan($this->eventId, $this->type);

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    assertEventSeatplans($this, function (?array $plans) use ($plan): void {
        expect($plans)->toHaveCount(1)
            ->and($plans[0]['found'])->toBeTrue()
            ->and($plans[0]['planName'])->toBe($plan->name)
            ->and($plans[0]['planUrl'])->toBe("/seatplans/{$this->eventId}/{$plan->id}")
            ->and($plans[0])->not->toHaveKey('document');
    });
});

it('shows it as soon as the event is concluded, even before its end date', function (): void {
    seatingPublishedPlan($this->eventId, $this->type);

    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));

    event(new EventConcluded(
        eventId: $this->eventId,
        brandId: (string) $this->brand->getKey(),
        concludedAt: now()->toIso8601String(),
    ));

    assertEventSeatplans($this, fn (?array $plans) => expect($plans)->toHaveCount(1));
});

it('lists every published plan, oldest first', function (): void {
    ['plan' => $first] = seatingPublishedPlan($this->eventId, $this->type);
    $this->travel(1)->minutes();
    ['plan' => $second] = seatingPublishedPlan($this->eventId, $this->type);

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    assertEventSeatplans($this, fn (?array $plans) => expect(array_column($plans, 'planName'))->toBe([$first->name, $second->name]));
});

it('shows nothing before the event has ended', function (string $now): void {
    seatingPublishedPlan($this->eventId, $this->type);

    $this->travelTo(CarbonImmutable::parse($now, 'UTC'));

    assertEventSeatplans($this, fn (?array $plans) => expect($plans)->toBe([]));
})->with([
    'ahead' => ['2026-11-01 12:00:00'],
    'running' => ['2026-11-21 12:00:00'],
]);

it('shows nothing for a cancelled event, which did not take place', function (): void {
    seatingPublishedPlan($this->eventId, $this->type);

    event(new EventCancelled(
        eventId: $this->eventId,
        brandId: (string) $this->brand->getKey(),
        reasonCode: 'other',
        cancelledAt: '2026-11-19 12:00:00',
    ));

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    assertEventSeatplans($this, fn (?array $plans) => expect($plans)->toBe([]));
});

it('shows nothing for a plan that is not published', function (): void {
    seatingPublishedPlan($this->eventId, $this->type, published: false);

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    assertEventSeatplans($this, fn (?array $plans) => expect($plans)->toBe([]));
});

it('owes the listing rule: an unlisted event reachable by its link shows no plan', function (): void {
    seatingPublishedPlan($this->eventId, $this->type);
    seatingListPublicly($this->eventId, (string) $this->brand->getKey(), 'unlisted');

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    assertEventSeatplans($this, fn (?array $plans) => expect($plans)->toBe([]));
});

it('is not on the page of a brand whose module is off', function (): void {
    seatingPublishedPlan($this->eventId, $this->type);
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('resources'));

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    assertEventSeatplans($this, fn (?array $plans) => expect($plans)->toBeNull());
});

it('tells the client through the plan answer whether the event has ended', function (): void {
    ['plan' => $plan] = seatingPublishedPlan($this->eventId, $this->type);
    $url = "/seatplans/{$this->eventId}/{$plan->id}";

    $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'UTC'));
    $this->getJson($url)->assertOk()->assertJsonPath('ended', false);

    Cache::store((string) config('cache.brand_store'))->flush();

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));
    $this->getJson($url)->assertOk()->assertJsonPath('ended', true);
});

it('marks a place taken on a past event through an operator reservation, and names nobody', function (): void {
    ['plan' => $plan, 'places' => $places] = seatingPublishedPlan($this->eventId, $this->type);

    $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'UTC'));

    app(ReservePlaceForOperator::class)->handle($places[0], (string) Str::ulid());

    $occupancy = $this->getJson("/seatplans/{$this->eventId}/{$plan->id}/occupancy")->assertOk()->json();

    expect($occupancy['places'][$places[0]->id])->toBe('occupied')
        ->and($occupancy['places'][$places[1]->id])->toBe('free')
        ->and($occupancy['namesEnabled'])->toBeFalse()
        ->and($occupancy['names'])->toBe([]);
});
