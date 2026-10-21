<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Events\StationChanged;
use Konventix\Resources\Models\Station;
use Konventix\Resources\Queries\EventStationsQuery;

/**
 * "The stations of an event" (ADR-0086): one Query for the console, filtered
 * by type and by what is on offer, bounded to the brands the caller works in;
 * and the replay command that announces the live stations again for a late
 * consumer. Helpers are prefixed `stationQuery` (.ai/rules/tests.md).
 */

/**
 * Names of the stations the Query lists for `$brandIds` and `$eventId`.
 *
 * @param  list<string>  $brandIds
 * @return list<string>
 */
function stationQueryNames(Actor $actor, array $brandIds, string $eventId, mixed $type = null, bool $availableOnly = false): array
{
    /** @var list<string> $names */
    $names = app(ActionDispatcher::class)->as($actor)
        ->query(EventStationsQuery::class, $brandIds, $eventId, $type, $availableOnly)
        ->pluck('name')
        ->all();

    return $names;
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->eventId = seatingEvent($this->brand);
    $this->plan = seatingPlan($this->eventId);
    seatingSave($this->plan, seatingDocument([
        seatingStation('Check-in', ['stationType' => 'checkin', 'x' => 1000]),
        seatingStation('Infopoint', ['stationType' => 'infopoint', 'x' => 2000]),
        seatingStation('Goods pickup', ['stationType' => 'pickup', 'x' => 3000]),
        seatingStation('Old pickup', ['stationType' => 'pickup', 'x' => 4000, 'active' => false]),
    ]));
    $this->system = Actor::system('resources:test');
});

it('lists the stations of an event by name, drafts and deactivated ones included', function (): void {
    expect(stationQueryNames($this->system, [$this->brand->id], $this->eventId))
        ->toBe(['Check-in', 'Goods pickup', 'Infopoint', 'Old pickup']);
});

it('filters by type, as an enum or as its wire value', function (): void {
    expect(stationQueryNames($this->system, [$this->brand->id], $this->eventId, StationType::Pickup))
        ->toBe(['Goods pickup', 'Old pickup'])
        ->and(stationQueryNames($this->system, [$this->brand->id], $this->eventId, 'checkin'))->toBe(['Check-in'])
        ->and(stationQueryNames($this->system, [$this->brand->id], $this->eventId, 'coffee_bar'))->toBe([]);
});

it('keeps only the stations on offer when asked: published plan, switched on', function (): void {
    expect(stationQueryNames($this->system, [$this->brand->id], $this->eventId, null, true))->toBe([]);

    app(PublishPlan::class)->handle($this->plan);

    expect(stationQueryNames($this->system, [$this->brand->id], $this->eventId, null, true))
        ->toBe(['Check-in', 'Goods pickup', 'Infopoint'])
        ->and(stationQueryNames($this->system, [$this->brand->id], $this->eventId, StationType::Pickup, true))
        ->toBe(['Goods pickup']);
});

it('does not list a removed station and never another event or brand', function (): void {
    $otherEvent = seatingEvent($this->brand);
    seatingSave(seatingPlan($otherEvent), seatingDocument([seatingStation('Elsewhere')]));

    $other = Brand::factory()->create();
    $this->withBrand($other);
    $foreignEvent = seatingEvent($other);
    seatingSave(seatingPlan($foreignEvent), seatingDocument([seatingStation('Foreign')]));
    $this->withBrand($this->brand);

    Station::withoutBrandScope()->where('name', 'Infopoint')->firstOrFail()->delete();

    expect(stationQueryNames($this->system, [$this->brand->id], $this->eventId))
        ->toBe(['Check-in', 'Goods pickup', 'Old pickup'])
        ->and(stationQueryNames($this->system, [$this->brand->id], $foreignEvent))->toBe([])
        ->and(stationQueryNames($this->system, [$other->id], $foreignEvent))->toBe(['Foreign'])
        ->and(stationQueryNames($this->system, [$this->brand->id], $otherEvent))->toBe(['Elsewhere']);
});

it('refuses a person without view-resources and keeps a brand user to their own brand', function (): void {
    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->query(EventStationsQuery::class, [$this->brand->id], $this->eventId))
        ->toThrow(AuthorizationDenied::class);

    $operator = Operator::query()->findOrFail($this->brand->operator_id);
    $sibling = Brand::factory()->for($operator)->create();
    $desk = brandConsoleUser($this->brand, ['platform.access-admin', 'resources.view-resources']);
    resourcesConsoleSignIn($operator, $desk, $this->brand->id);
    $actor = Actor::fromPrincipal($desk);

    expect(stationQueryNames($actor, [$this->brand->id, $sibling->id], $this->eventId))
        ->toBe(['Check-in', 'Goods pickup', 'Infopoint', 'Old pickup'])
        ->and(stationQueryNames($actor, [$sibling->id], $this->eventId))->toBe([]);
});

it('announces every live station again with the artisan command, one event, or none for another event', function (): void {
    app(PublishPlan::class)->handle($this->plan);
    $other = seatingPlan(seatingEvent($this->brand));
    seatingSave($other, seatingDocument([seatingStation('Elsewhere')]));
    Station::withoutBrandScope()->where('name', 'Infopoint')->firstOrFail()->delete();

    Event::fake([StationChanged::class]);

    $this->artisan('resources:replay-stations')
        ->expectsOutputToContain('Re-announced 4 station(s)')
        ->assertSuccessful();

    Event::assertDispatchedTimes(StationChanged::class, 4);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->name === 'Goods pickup'
        && $event->type === 'pickup'
        && $event->active === true
        && $event->published === true
        && $event->removed === false
        && $event->eventId === $this->eventId
        && $event->planId === $this->plan->id
        && $event->brandId === $this->brand->id);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->name === 'Old pickup' && $event->active === false);
    Event::assertNotDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->name === 'Infopoint');

    $this->artisan('resources:replay-stations', ['--event' => $this->eventId])
        ->expectsOutputToContain('Re-announced 3 station(s)')
        ->assertSuccessful();
});
