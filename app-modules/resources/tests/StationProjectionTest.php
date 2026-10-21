<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Events\PlanSaved;
use Konventix\Resources\Events\StationChanged;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\Station;
use Konventix\Resources\Planning\ValidatePlan;
use Konventix\Resources\Plans\StationProjector;
use Konventix\Resources\Support\PlanConsoleReader;

/**
 * Stations as plan elements (ADR-0086, D-RES-01): `SavePlan` projects every
 * `station` element into `resource_stations`, id for id, with the world
 * position and the world heading; `PublishPlan` and `UnpublishPlan` carry the
 * plan's state onto the rows; every change another module cares about is a
 * `StationChanged` after the commit. Helpers are prefixed `seating`
 * (.ai/rules/tests.md); `seatingStation()` lives in Helpers.php.
 */

/**
 * The plan's station rows, soft-deleted ones included, keyed by id.
 *
 * @return Collection<string, Station>
 */
function seatingStations(Plan $plan): Collection
{
    /** @var Collection<string, Station> $rows */
    $rows = Station::withoutBrandScope()->withTrashed()->where('plan_id', $plan->id)->get()->keyBy('id');

    return $rows;
}

it('projects a station with its name, type, position, heading and the plan\'s ids', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $plan = seatingPlan($eventId);

    $desk = seatingStation('Welcome desk', ['stationType' => 'checkin', 'x' => 4000, 'y' => 2500, 'rotation' => 90]);
    $result = seatingSave($plan, seatingDocument([$desk]));
    $row = seatingStations($plan)->get($desk['id']);

    expect($row)->not->toBeNull()
        ->and($row->name)->toBe('Welcome desk')
        ->and($row->type)->toBe(StationType::Checkin)
        ->and($row->x_mm)->toBe(4000)
        ->and($row->y_mm)->toBe(2500)
        ->and($row->heading_degrees)->toBe(90.0)
        ->and($row->active)->toBeTrue()
        ->and($row->is_published)->toBeFalse()
        ->and($row->plan_id)->toBe($plan->id)
        ->and($row->event_id)->toBe($eventId)
        ->and($row->brand_id)->toBe($brand->id)
        ->and($row->deleted_at)->toBeNull()
        ->and($result->changedPlaceIds)->toBe([]);
});

it('stores the world position and heading of a station inside a rotated zone', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEvent($brand));

    // The zone sits at (10000, 5000) turned a quarter clockwise, so a child at
    // local (2000, 0) lands at (10000, 7000) and its own 45 degrees make 135.
    $zone = seatingZone(['x' => 10000, 'y' => 5000, 'rotation' => 90]);
    $station = seatingStation('Coffee', ['stationType' => 'coffee_bar', 'parentId' => $zone['id'], 'x' => 2000, 'y' => 0, 'rotation' => 45]);

    seatingSave($plan, seatingDocument([$zone, $station]));
    $row = seatingStations($plan)->get($station['id']);

    expect($row->x_mm)->toBe(10000)
        ->and($row->y_mm)->toBe(7000)
        ->and($row->heading_degrees)->toBe(135.0);
});

it('wraps every heading into zero to 360 degrees with two decimals', function (float $given, float $expected): void {
    expect(StationProjector::heading($given))->toBe($expected);
})->with([
    'plain' => [90.0, 90.0],
    'full turn' => [360.0, 0.0],
    'more than a turn' => [450.0, 90.0],
    'negative' => [-90.0, 270.0],
    'tiny negative' => [-0.001, 0.0],
    'just short of a turn' => [359.999, 0.0],
    'rounded' => [12.3456, 12.35],
    'negative zero' => [-0.0, 0.0],
]);

it('reads an absent active flag as active and keeps an explicit false', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEvent($brand));

    $implicit = seatingStation('Implicit', ['active' => null, 'x' => 1000]);
    $off = seatingStation('Off', ['active' => false, 'x' => 2000]);
    seatingSave($plan, seatingDocument([$implicit, $off]));
    $rows = seatingStations($plan);

    expect($rows->get($implicit['id'])->active)->toBeTrue()
        ->and($rows->get($off['id'])->active)->toBeFalse();
});

it('announces a new station and a change of name, type or active, but not a move or a turn', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $plan = seatingPlan($eventId);
    $desk = seatingStation('Desk');

    Event::fake([StationChanged::class]);
    seatingSave($plan, seatingDocument([$desk]));

    Event::assertDispatchedTimes(StationChanged::class, 1);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->stationId === $desk['id']
        && $event->planId === $plan->id
        && $event->eventId === $eventId
        && $event->brandId === $brand->id
        && $event->name === 'Desk'
        && $event->type === 'infopoint'
        && $event->active === true
        && $event->published === false
        && $event->removed === false);

    // Moved and turned: the row follows, nothing is announced.
    seatingSave($plan, seatingDocument([array_merge($desk, ['x' => 3000, 'y' => 1000, 'rotation' => 180])]));
    $row = seatingStations($plan)->get($desk['id']);

    expect($row->x_mm)->toBe(3000)
        ->and($row->y_mm)->toBe(1000)
        ->and($row->heading_degrees)->toBe(180.0);
    Event::assertDispatchedTimes(StationChanged::class, 1);

    // Renamed, retyped, switched off: one event each time, carrying the new state.
    seatingSave($plan, seatingDocument([array_merge($desk, ['label' => 'Pickup', 'stationType' => 'pickup', 'active' => false])]));
    $row = seatingStations($plan)->get($desk['id']);

    expect($row->name)->toBe('Pickup')
        ->and($row->type)->toBe(StationType::Pickup)
        ->and($row->active)->toBeFalse();
    Event::assertDispatchedTimes(StationChanged::class, 2);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->name === 'Pickup'
        && $event->type === 'pickup'
        && $event->active === false
        && $event->removed === false);

    // An unchanged save says nothing.
    seatingSave($plan, seatingDocument([array_merge($desk, ['label' => 'Pickup', 'stationType' => 'pickup', 'active' => false])]));
    Event::assertDispatchedTimes(StationChanged::class, 2);
});

it('soft-deletes a removed station, announces its removal and revives it when it returns', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEvent($brand));
    $kept = seatingStation('Kept', ['x' => 1000]);
    $gone = seatingStation('Gone', ['x' => 2000, 'stationType' => 'pickup']);

    seatingSave($plan, seatingDocument([$kept, $gone]));

    Event::fake([StationChanged::class]);
    seatingSave($plan, seatingDocument([$kept]));

    expect(seatingStations($plan)->get($gone['id'])->deleted_at)->not->toBeNull()
        ->and(seatingStations($plan)->get($kept['id'])->deleted_at)->toBeNull()
        ->and(Station::withoutBrandScope()->where('plan_id', $plan->id)->count())->toBe(1);
    Event::assertDispatchedTimes(StationChanged::class, 1);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->stationId === $gone['id']
        && $event->removed === true
        && $event->name === 'Gone'
        && $event->type === 'pickup');

    seatingSave($plan, seatingDocument([$kept, $gone]));

    expect(seatingStations($plan)->get($gone['id'])->deleted_at)->toBeNull();
    Event::assertDispatchedTimes(StationChanged::class, 2);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->stationId === $gone['id'] && $event->removed === false);
});

it('removes the station when the element is deleted together with its zone', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEvent($brand));
    $zone = seatingZone();
    $station = seatingStation('In the hall', ['parentId' => $zone['id']]);

    seatingSave($plan, seatingDocument([$zone, $station]));
    seatingSave($plan, seatingDocument([]));

    expect(seatingStations($plan)->get($station['id'])->deleted_at)->not->toBeNull();
});

it('follows the plan\'s published state on save, publish and unpublish, and announces each move once', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEvent($brand));
    $one = seatingStation('One', ['x' => 1000]);
    $two = seatingStation('Two', ['x' => 2000, 'stationType' => 'pickup', 'active' => false]);
    seatingSave($plan, seatingDocument([$one, $two]));

    Event::fake([StationChanged::class]);
    app(PublishPlan::class)->handle($plan);

    expect(seatingStations($plan)->every(fn (Station $station): bool => $station->is_published))->toBeTrue();
    Event::assertDispatchedTimes(StationChanged::class, 2);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->stationId === $two['id']
        && $event->published === true
        && $event->active === false);

    // Publishing a published plan is a no-op.
    app(PublishPlan::class)->handle($plan);
    Event::assertDispatchedTimes(StationChanged::class, 2);

    // A save on a published plan keeps the flag.
    seatingSave($plan, seatingDocument([$one, $two, seatingStation('Three', ['x' => 3000])]));
    expect(seatingStations($plan)->every(fn (Station $station): bool => $station->is_published))->toBeTrue();
    Event::assertDispatchedTimes(StationChanged::class, 3);

    app(UnpublishPlan::class)->handle($plan);

    expect(seatingStations($plan)->every(fn (Station $station): bool => ! $station->is_published))->toBeTrue();
    Event::assertDispatchedTimes(StationChanged::class, 6);
    Event::assertDispatched(StationChanged::class, fn (StationChanged $event): bool => $event->stationId === $one['id'] && $event->published === false);
});

it('announces nothing and writes nothing when the save is refused', function (): void {
    $brand = $this->withBrand();
    $plan = seatingPlan(seatingEvent($brand));
    $desk = seatingStation('Desk');
    $nameless = seatingStation('', ['x' => 5000]);

    Event::fake([StationChanged::class, PlanSaved::class]);

    expect(fn () => seatingSave($plan, seatingDocument([$desk, $nameless])))->toThrow(ValidationException::class);

    expect(seatingStations($plan))->toHaveCount(0)
        ->and($plan->fresh()->version)->toBe(0);
    Event::assertNotDispatched(StationChanged::class);
    Event::assertNotDispatched(PlanSaved::class);
});

it('refuses a station id that already exists under another plan and leaves that row alone', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $first = seatingPlan($eventId, ['name' => 'Hall 1']);
    $second = seatingPlan($eventId, ['name' => 'Hall 2']);
    $desk = seatingStation('Desk');

    seatingSave($first, seatingDocument([$desk]));

    try {
        seatingSave($second, seatingDocument([array_merge($desk, ['label' => 'Stolen'])]));
        $this->fail('Expected ValidationException.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['document.elements.0.id']);
    }

    $dry = fn () => app(ValidatePlan::class)->dryRun($second, new PlanSaveData(
        expectedVersion: $second->version,
        document: seatingDocument([$desk]),
        resolutions: [],
    ));

    expect($dry)->toThrow(ValidationException::class)
        ->and(seatingStations($second))->toHaveCount(0)
        ->and(seatingStations($first)->get($desk['id'])->name)->toBe('Desk')
        ->and(seatingStations($first)->get($desk['id'])->plan_id)->toBe($first->id);
});

it('keeps stations out of the places: no resources row, no occupancy entry', function (): void {
    $brand = $this->withBrand();
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId);
    $seat = seatingPlace($type->id, 'A-01');
    $desk = seatingStation('Desk', ['x' => 5000]);

    $result = seatingSave($plan, seatingDocument([$seat, $desk]));
    app(PublishPlan::class)->handle($plan);

    $ids = Resource::withoutBrandScope()->withTrashed()->where('plan_id', $plan->id)->pluck('id')->all();
    $occupancy = app(PlanConsoleReader::class)->occupancy($plan->fresh(), false);

    expect($ids)->toBe([$seat['id']])
        ->and($result->changedPlaceIds)->toBe([$seat['id']])
        ->and(array_keys($occupancy->places))->toBe([$seat['id']]);
});

it('projects stations of two events side by side, each with its own event id', function (): void {
    $brand = $this->withBrand();
    $eventA = seatingEvent($brand);
    $eventB = seatingEvent($brand);
    $planA = seatingPlan($eventA);
    $planB = seatingPlan($eventB);
    $a = seatingStation('A desk');
    $b = seatingStation('B desk');

    seatingSave($planA, seatingDocument([$a]));
    seatingSave($planB, seatingDocument([$b]));

    expect(seatingStations($planA)->get($a['id'])->event_id)->toBe($eventA)
        ->and(seatingStations($planB)->get($b['id'])->event_id)->toBe($eventB)
        ->and(Station::withoutBrandScope()->where('brand_id', Brand::query()->value('id'))->count())->toBe(2);
});
