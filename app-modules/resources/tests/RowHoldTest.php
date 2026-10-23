<?php

declare(strict_types=1);

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Resources\Actions\CreateSeatClaims;
use Konventix\Resources\Actions\ExpireResourceHolds;
use Konventix\Resources\Actions\FulfilResourceClaims;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;

/**
 * The checkout's row hold (#612, ADR-0090 point 4, design §6.2/§6.3/§6.5):
 * the smallest fitting completely empty row, every place held in ascending id
 * order with the row-hold clock (or none), nothing written without a row, a
 * row with a foreign booking, a blocked place or a foreign category skipped,
 * and the sweep giving a row back whole.
 *
 * Helpers prefixed `rowHold*` (Pest helpers are process-global).
 *
 * @return array{brandId: string, eventId: string, typeId: string, plan: Plan, type: ResourceType}
 */
function rowHoldScene(Brand $brand, bool $published = true): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => $published ? now() : null]);

    return ['brandId' => $brand->id, 'eventId' => $eventId, 'typeId' => $type->id, 'plan' => $plan, 'type' => $type];
}

it('holds the smallest fitting empty row, every place, on the clock', function (): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 10, 'Reihe 1');
    $small = seatingRowOfPlaces($scene['plan'], $scene['type'], 8, 'Reihe 2');
    seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 3');

    $result = seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10));

    expect($result)->not->toBeNull()
        ->and($result->seatRowId)->toBe($small['row']->id)
        ->and($result->label)->toBe('Reihe 2')
        ->and($result->seatCount)->toBe(8)
        ->and($result->holdExpiresAt)->not->toBeNull();

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($result->claimId);
    $bookings = seatingClaimBookings($claim->id);

    expect($claim->state)->toBe(ClaimState::Placed)
        ->and($claim->seat_row_id)->toBe($small['row']->id)
        ->and($claim->quantity)->toBe(8)
        ->and($claim->row_seats_min)->toBe(6)
        ->and($claim->row_seats_max)->toBe(10)
        ->and($bookings)->toHaveCount(8)
        ->and($bookings->pluck('resource_id')->sort()->values()->all())->toBe(collect($small['places'])->pluck('id')->sort()->values()->all())
        ->and($bookings->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Held && $booking->admission_id === null))->toBeTrue()
        ->and($bookings->first()->hold_expires_at?->diffInMinutes(now()->addMinutes(30), true))->toBeLessThan(1);
});

it('holds without a clock for an approval or an invoice type', function (bool $clocked, bool $awaitingApproval): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');

    $result = seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6, clocked: $clocked, awaitingApproval: $awaitingApproval));

    expect($result?->holdExpiresAt)->toBeNull()
        ->and(seatingClaimBookings((string) $result?->claimId)->every(fn (ResourceBooking $booking): bool => $booking->hold_expires_at === null))->toBeTrue();

    // The sweep never sees a hold without a clock.
    $this->travel(2)->hours();
    app(ExpireResourceHolds::class)->handle();

    expect(seatingClaimBookings((string) $result?->claimId))->toHaveCount(6);
})->with([
    'approval' => [true, true],
    'invoice' => [false, false],
]);

it('answers null and writes nothing when no fitting empty row is left', function (): void {
    $scene = rowHoldScene($this->withBrand());
    $taken = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    seatingOccupy($taken['places'][3]);
    seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2');
    Event::fake([RowHoldRecorded::class]);

    $claims = ResourceClaim::withoutBrandScope()->count();
    $bookings = ResourceBooking::withoutBrandScope()->count();

    expect(seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10)))->toBeNull()
        ->and(ResourceClaim::withoutBrandScope()->count())->toBe($claims)
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe($bookings);

    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::NONE_FREE);
});

it('rules out a row with a blocked place, a place of another category or an unpublished plan', function (): void {
    $brand = $this->withBrand();
    $scene = rowHoldScene($brand);
    $other = seatingCategory($scene['eventId'], 'loge', 'chart-2');

    $blocked = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    Resource::withoutBrandScope()->whereKey($blocked['places'][0]->id)->update(['blocked' => true]);

    $mixed = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 2');
    Resource::withoutBrandScope()->whereKey($mixed['places'][5]->id)->update(['resource_type_id' => $other->id]);

    $draft = seatingPlan($scene['eventId']);
    seatingRowOfPlaces($draft, $scene['type'], 6, 'Reihe 9');

    $request = seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6);

    expect(app(RowSeating::class)->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6))->toBe(0)
        ->and(seatingHoldRow($request))->toBeNull();

    $fitting = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 3');

    expect(seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6))?->seatRowId)->toBe($fitting['row']->id);
});

it('offers a groups-only row and counts only the empty fitting rows', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $scene = rowHoldScene($brand);
    $groups = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1', groupsOnly: true);
    seatingRowOfPlaces($scene['plan'], $scene['type'], 12, 'Reihe 2');
    $occupied = seatingRowOfPlaces($scene['plan'], $scene['type'], 7, 'Reihe 3');
    seatingOccupy($occupied['places'][0]);

    $seating = app(RowSeating::class);

    expect($seating->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10))->toBe(1)
        ->and($seating->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 12))->toBe(2)
        ->and($seating->fittingRows($scene['brandId'], $scene['eventId'], [(string) Str::ulid()], 6, 12))->toBe(0)
        ->and($seating->holdRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10))?->seatRowId)->toBe($groups['row']->id)
        ->and($seating->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10))->toBe(0);
});

it('takes no row for a brand without Resources', function (): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    $seating = app(RowSeating::class);

    expect($seating->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10))->toBe(0)
        ->and($seating->holdRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 10)))->toBeNull()
        ->and(ResourceClaim::withoutBrandScope()->count())->toBe(0);
});

it('takes the next row when a place of the first is taken, never half a row', function (): void {
    $scene = rowHoldScene($this->withBrand());
    $first = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    $second = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 2');
    Event::fake([RowHoldRecorded::class, ResourceBookingRefused::class]);

    // A single ticket takes the fifth place of the first row between the
    // row's re-check and its inserts: the moment the constraint, not the
    // re-check, has to decide (design §6.3).
    $lastId = collect($first['places'])->pluck('id')->sort()->values()->last();
    $sneaked = false;
    ResourceBooking::creating(function (ResourceBooking $booking) use (&$sneaked, $first, $lastId): void {
        if ($sneaked || $booking->claim_id === null || $booking->resource_id === $lastId || ! in_array($booking->resource_id, collect($first['places'])->pluck('id')->all(), true)) {
            return;
        }

        $sneaked = true;
        seatingOccupy(Resource::withoutBrandScope()->findOrFail($lastId));
    });

    $result = seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6));

    expect($sneaked)->toBeTrue()
        ->and($result?->seatRowId)->toBe($second['row']->id)
        ->and(seatingClaimBookings((string) $result?->claimId))->toHaveCount(6)
        // Nothing of the first row stayed with the row claim. (The staged
        // single lives in this process's transaction, inside the savepoint
        // it made fail, and rolls back with it; the probe races real ones.)
        ->and(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($first['places'])->pluck('id'))->where('claim_id', $result?->claimId)->exists())->toBeFalse()
        ->and(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($first['places'])->pluck('id'))->whereIn('state', BookingState::occupyingValues())->exists())->toBeFalse();

    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::LOST_RACE && $recorded->seatRowId === $first['row']->id);
    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::HELD && $recorded->seatRowId === $second['row']->id);
    Event::assertDispatched(ResourceBookingRefused::class, fn (ResourceBookingRefused $refused): bool => $refused->reason === 'unavailable');
});

it('inserts the places of a row in ascending id order', function (): void {
    $scene = rowHoldScene($this->withBrand());
    $row = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    $inserted = [];
    ResourceBooking::creating(function (ResourceBooking $booking) use (&$inserted): void {
        $inserted[] = $booking->resource_id;
    });

    seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6));

    $ids = collect($row['places'])->pluck('id')->all();
    sort($ids);

    expect($inserted)->toBe($ids);
});

it('lets a deadlock through, rolls the attempt back and records it after the rollback', function (): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    Event::fake([RowHoldRecorded::class, ResourceBookingRefused::class]);

    // A staged deadlock: PostgreSQL's own message, so Laravel treats it as
    // the concurrency error it would be.
    ResourceBooking::creating(function (): void {
        throw new QueryException('pgsql', 'insert into "resource_bookings"', [], new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'));
    });

    $thrown = null;

    try {
        DB::transaction(fn () => seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6)));
    } catch (DeadlockException|QueryException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull();

    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::DEADLOCK);
    Event::assertDispatched(ResourceBookingRefused::class, fn (ResourceBookingRefused $refused): bool => $refused->reason === 'deadlock');
    Event::assertNotDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::HELD);
});

it('expires a row claim together, back to unplaced with its row', function (): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    $single = seatingPublishedResource($scene['type'], 'Booth 1');
    $direct = seatingHold($single, seatingWindow($scene['eventId']));
    $direct->forceFill(['hold_expires_at' => now()->addMinutes(5)])->save();
    $result = seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6));
    Event::fake([RowHoldRecorded::class]);

    $this->travel(20)->minutes();
    expect(app(ExpireResourceHolds::class)->handle())->toBe(1)
        ->and(seatingClaimBookings((string) $result?->claimId))->toHaveCount(6);

    $this->travel(15)->minutes();
    expect(app(ExpireResourceHolds::class)->handle())->toBe(6);

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId);

    expect(seatingClaimBookings($claim->id))->toHaveCount(0)
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('state', BookingState::Expired->value)->count())->toBe(6)
        ->and($claim->state)->toBe(ClaimState::Unplaced)
        ->and($claim->seat_row_id)->toBe($result?->seatRowId);

    Event::assertDispatchedTimes(RowHoldRecorded::class, 1);
});

it('gives the whole row back when the registration is cancelled or rejected', function (string $how): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');
    $request = seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6, awaitingApproval: $how === 'rejected');
    $result = seatingHoldRow($request);

    $how === 'rejected'
        ? seatingRejectRegistration($request->registrationId)
        : seatingCancelRegistration($request->registrationId);

    expect(seatingClaimBookings((string) $result?->claimId))->toHaveCount(0)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId)->state)->toBe(ClaimState::Released)
        ->and(app(RowSeating::class)->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6))->toBe(0);

    $this->activateModule('resources');

    expect(app(RowSeating::class)->fittingRows($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6))->toBe(1);
})->with(['cancelled', 'rejected']);

it('leaves a row grant to the row hold when the seat claims are created', function (): void {
    $scene = rowHoldScene($this->withBrand());

    $created = app(CreateSeatClaims::class)->handle(
        registrationId: (string) Str::ulid(),
        eventId: $scene['eventId'],
        brandId: $scene['brandId'],
        registrantUserId: null,
        grants: [seatingRowGrantPayload([$scene['typeId']])],
    );

    expect($created)->toBe([]);
});

it('holds the places of a multi-place claim in ascending id order and answers them in plan order', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingUnitType($eventId);
    // Created in reverse: the natural order (A-1, A-2, A-3) is the reverse of the id order.
    $third = seatingPublishedResource($type, 'A-3');
    $second = seatingPublishedResource($type, 'A-2');
    $first = seatingPublishedResource($type, 'A-1');
    $inserted = [];
    ResourceBooking::creating(function (ResourceBooking $booking) use (&$inserted): void {
        $inserted[] = $booking->resource_id;
    });

    $bookings = app(FulfilResourceClaims::class)->handle((string) Str::ulid(), $eventId, $brand->id, [seatingClaimGrant($type->id, 2)]);

    expect($inserted)->toBe([$second->id, $first->id])
        ->and(array_map(fn (ResourceBooking $booking): string => $booking->resource_id, $bookings))->toBe([$first->id, $second->id])
        ->and($third->id)->not->toBeIn($inserted);
});

it('confirms nothing for a brand without Resources', function (): void {
    $scene = rowHoldScene($this->withBrand());
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');

    $registrationId = seatingConfirm($scene['eventId'], $scene['brandId'], [seatingRowGrantPayload([$scene['typeId']])]);

    expect(ResourceClaim::withoutBrandScope()->where('registration_id', $registrationId)->count())->toBe(0);
});

it('counts what became of the rows, by outcome', function (): void {
    $brand = $this->withBrand();
    $scene = rowHoldScene($brand);
    seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 1');

    seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6));
    seatingHoldRow(seatingRowHoldRequest($scene['brandId'], $scene['eventId'], [$scene['typeId']], 6, 6));

    expect(seatingMetricsRendered())
        ->toContain('konventix_resource_row_holds_total{brand="'.$brand->slug.'",outcome="held"} 1')
        ->toContain('konventix_resource_row_holds_total{brand="'.$brand->slug.'",outcome="none_free"} 1');
});
