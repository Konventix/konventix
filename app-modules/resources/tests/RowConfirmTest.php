<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Resources\Actions\ExpireResourceHolds;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\RowHoldRecorded;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\UnplacedClaimsQuery;

/**
 * The payment or the deferral confirms a row ticket's row (#612, ADR-0090
 * point 4, design §6.4/§6.5): held places are confirmed and lose their clock,
 * a row whose hold ran out is taken again — the same row if it is still
 * empty, else the first fitting one, a new size through `SeatUnitLedger` —
 * and a row ticket left without a row stays visible. Through the real
 * listeners on Registration's events.
 *
 * Helpers prefixed `rowConfirm*` (Pest helpers are process-global).
 *
 * @return object{calls: list<array{0: string, 1: string, 2: int, 3: string}>, refuse: bool}
 */
function rowConfirmLedger(bool $refuse = false): object
{
    $ledger = new class($refuse) implements SeatUnitLedger
    {
        /** @var list<array{0: string, 1: string, 2: int, 3: string}> */
        public array $calls = [];

        public function __construct(public bool $refuse) {}

        public function adjust(string $brandId, string $registrationId, int $seatUnits, string $changeId): SeatUnitAdjustment
        {
            $this->calls[] = [$brandId, $registrationId, $seatUnits, $changeId];

            return $this->refuse
                ? SeatUnitAdjustment::refused(SeatUnitAdjustment::REFUSED_QUOTA_EXHAUSTED)
                : SeatUnitAdjustment::applied(6, $seatUnits);
        }
    };

    app()->instance(SeatUnitLedger::class, $ledger);

    return $ledger;
}

/**
 * @return array{brandId: string, eventId: string, typeId: string, plan: Plan, type: ResourceType}
 */
function rowConfirmScene(Brand $brand): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);

    return ['brandId' => $brand->id, 'eventId' => $eventId, 'typeId' => $type->id, 'plan' => seatingPlan($eventId, ['published_at' => now()]), 'type' => $type];
}

function rowConfirmAwaiting(array $scene, string $registrationId, string $provider = 'bank_transfer'): void
{
    event(new RegistrationAwaitingDeferredSettlement(
        registrationId: $registrationId,
        brandId: $scene['brandId'],
        eventId: $scene['eventId'],
        registrationTypeId: (string) Str::ulid(),
        registrantUserId: (string) Str::ulid(),
        provider: $provider,
        grants: [seatingRowGrantPayload([$scene['typeId']], 6, 10)],
        awaitingSince: now()->toIso8601String(),
    ));
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
    $this->scene = rowConfirmScene($this->brand);
});

it('confirms the held row on payment, clears the clock, and adds nothing the second time', function (): void {
    seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 8, 'Reihe 1');
    $request = seatingRowHoldRequest($this->scene['brandId'], $this->scene['eventId'], [$this->scene['typeId']], 6, 10);
    $result = seatingHoldRow($request);
    Event::fake([RowHoldRecorded::class]);
    $ledger = rowConfirmLedger();

    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']])], $request->registrationId);

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId);
    $bookings = seatingClaimBookings($claim->id);

    expect($bookings)->toHaveCount(8)
        ->and($bookings->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed && $booking->hold_expires_at === null))->toBeTrue()
        ->and($claim->state)->toBe(ClaimState::Placed)
        ->and($claim->confirmed_at)->not->toBeNull()
        ->and($ledger->calls)->toBe([])
        // The row claim is the one claim of the registration.
        ->and(ResourceClaim::withoutBrandScope()->where('registration_id', $request->registrationId)->count())->toBe(1);

    $ids = $bookings->modelKeys();
    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']])], $request->registrationId);

    expect(seatingClaimBookings($claim->id)->modelKeys())->toBe($ids);
    Event::assertDispatchedTimes(RowHoldRecorded::class, 1);
    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::CONFIRMED);
});

it('takes the same row again when the payment comes after the hold ran out', function (): void {
    $row = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 8, 'Reihe 1');
    seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 6, 'Reihe 2');
    $request = seatingRowHoldRequest($this->scene['brandId'], $this->scene['eventId'], [$this->scene['typeId']], 8, 8);
    $result = seatingHoldRow($request);
    $ledger = rowConfirmLedger();

    $this->travel(31)->minutes();
    app(ExpireResourceHolds::class)->handle();
    Event::fake([RowHoldRecorded::class]);

    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']], 8, 8)], $request->registrationId);

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId);

    expect($claim->state)->toBe(ClaimState::Placed)
        ->and($claim->seat_row_id)->toBe($row['row']->id)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(8)
        ->and(seatingClaimBookings($claim->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed))->toBeTrue()
        ->and($ledger->calls)->toBe([]);

    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::RETAKEN);
});

it('takes the first fitting row when the old one is gone, and moves the quota to its seats', function (): void {
    $old = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 6, 'Reihe 1');
    $other = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 9, 'Reihe 2');
    $request = seatingRowHoldRequest($this->scene['brandId'], $this->scene['eventId'], [$this->scene['typeId']], 6, 10);
    $result = seatingHoldRow($request);
    $ledger = rowConfirmLedger();

    // The clock ran out while the hosted checkout was open, the sweep gave
    // the row back, and a single ticket sat down in it meanwhile.
    $this->travel(31)->minutes();
    app(ExpireResourceHolds::class)->handle();
    seatingOccupy($old['places'][2]);

    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']])], $request->registrationId);

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId);

    expect($claim->state)->toBe(ClaimState::Placed)
        ->and($claim->seat_row_id)->toBe($other['row']->id)
        ->and($claim->quantity)->toBe(9)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(9)
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('state', BookingState::Expired->value)->count())->toBe(6)
        ->and($ledger->calls)->toBe([[$this->scene['brandId'], $request->registrationId, 9, $claim->id]]);
});

it('leaves a paid row ticket without a row visible when no row fits or the quota refuses', function (bool $refuse): void {
    $old = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 6, 'Reihe 1');
    $other = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 9, 'Reihe 2');
    $request = seatingRowHoldRequest($this->scene['brandId'], $this->scene['eventId'], [$this->scene['typeId']], 6, 10);
    $result = seatingHoldRow($request);
    $ledger = rowConfirmLedger(refuse: $refuse);
    $waiting = ResourceClaim::factory()->forEvent($this->scene['eventId'])->create(['created_at' => now()->subDay()]);

    $this->travel(31)->minutes();
    app(ExpireResourceHolds::class)->handle();
    seatingOccupy($old['places'][0]);

    if (! $refuse) {
        seatingOccupy($other['places'][0]);
    }

    Event::fake([RowHoldRecorded::class]);
    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']])], $request->registrationId);

    $claim = ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId);

    expect($claim->state)->toBe(ClaimState::Unplaced)
        ->and($claim->confirmed_at)->not->toBeNull()
        ->and($claim->seat_row_id)->toBe($old['row']->id)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(0)
        // The organiser's list puts it before an older unplaced claim.
        ->and(app(UnplacedClaimsQuery::class)->for(Actor::system('resources:test'), [$this->scene['brandId']], $this->scene['eventId'])->pluck('id')->all())->toBe([$claim->id, $waiting->id])
        ->and(seatingMetricsScrape())->toContain('konventix_resource_row_claims_without_row{brand="'.$this->brand->slug.'"} 1')
        ->and(count($ledger->calls))->toBe($refuse ? 1 : 0);

    Event::assertDispatched(RowHoldRecorded::class, fn (RowHoldRecorded $recorded): bool => $recorded->outcome === RowHoldRecorded::NONE_FREE);
})->with(['no row fits' => [false], 'the quota refuses' => [true]]);

it('keeps the row confirmed while a bank transfer is open, adds nothing on payment, and frees it on cancellation', function (): void {
    seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 7, 'Reihe 1');
    $request = seatingRowHoldRequest($this->scene['brandId'], $this->scene['eventId'], [$this->scene['typeId']], 6, 10);
    $result = seatingHoldRow($request);

    rowConfirmAwaiting($this->scene, $request->registrationId);

    $bookings = seatingClaimBookings((string) $result?->claimId);

    expect($bookings)->toHaveCount(7)
        ->and($bookings->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed && $booking->hold_expires_at === null))->toBeTrue();

    // Days later: the sweep never touches it, the payment adds nothing.
    $this->travel(10)->days();
    app(ExpireResourceHolds::class)->handle();
    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']])], $request->registrationId);

    expect(seatingClaimBookings((string) $result?->claimId)->modelKeys())->toBe($bookings->modelKeys());

    // The operator cancels the unpaid order by hand: Registration cancels.
    seatingCancelRegistration($request->registrationId);

    expect(seatingClaimBookings((string) $result?->claimId))->toHaveCount(0)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId)->state)->toBe(ClaimState::Released);
});

it('creates the row claim and takes a row for a confirmation that arrives without one', function (): void {
    $row = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 6, 'Reihe 1');
    $ledger = rowConfirmLedger();

    $registrationId = seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']])]);

    $claim = seatingClaimFor($registrationId);

    expect($claim->isRowClaim())->toBeTrue()
        ->and($claim->state)->toBe(ClaimState::Placed)
        ->and($claim->seat_row_id)->toBe($row['row']->id)
        ->and(seatingClaimBookings($claim->id))->toHaveCount(6)
        ->and($ledger->calls)->toBe([[$this->scene['brandId'], $registrationId, 6, $claim->id]]);
});

it('releases a hold past its clock that the sweep has not reached yet and takes the row again', function (): void {
    $row = seatingRowOfPlaces($this->scene['plan'], $this->scene['type'], 6, 'Reihe 1');
    $request = seatingRowHoldRequest($this->scene['brandId'], $this->scene['eventId'], [$this->scene['typeId']], 6, 6);
    $result = seatingHoldRow($request);
    $held = seatingClaimBookings((string) $result?->claimId)->modelKeys();
    rowConfirmLedger();

    $this->travel(31)->minutes();
    seatingConfirm($this->scene['eventId'], $this->scene['brandId'], [seatingRowGrantPayload([$this->scene['typeId']], 6, 6)], $request->registrationId);

    expect(ResourceBooking::withoutBrandScope()->whereIn('id', $held)->pluck('state')->unique()->all())->toBe([BookingState::Released])
        ->and(seatingClaimBookings((string) $result?->claimId))->toHaveCount(6)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId)->seat_row_id)->toBe($row['row']->id);
});
