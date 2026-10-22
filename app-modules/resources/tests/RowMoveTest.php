<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Seating\SeatUnitAdjustment;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\MoveRowClaim;
use Konventix\Resources\Actions\SwapRowSeats;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\RowClaimMoved;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\RowSeatMails;

/**
 * Moving a row ticket to another row (#613, ADR-0090 point 6, design §7.3,
 * D-RES-10/12): the picks follow by position, holders without a counterpart
 * are unpicked and told, the quota follows the seat count through
 * `SeatUnitLedger` and a refusal rolls everything back; the buyer's switch
 * keeps to the size range, waits for the tickets and ends at the event's
 * start; the organiser may leave the range down to the people; and only the
 * organiser swaps two holders.
 *
 * Helpers prefixed `rowMove*` (Pest helpers are process-global).
 *
 * @return object{calls: list<array{0: string, 1: string, 2: int, 3: string}>, refuse: bool}
 */
function rowMoveLedger(bool $refuse = false): object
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
                : SeatUnitAdjustment::applied(10, $seatUnits);
        }
    };

    app()->instance(SeatUnitLedger::class, $ledger);

    return $ledger;
}

/**
 * A person Messaging can write to: its recipient read model is filled only by
 * `UserRegistered` (the `orderMailsRecipient()` pattern).
 */
function rowMoveRecipient(string $brandId): User
{
    $user = User::factory()->create();

    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

/** Each holder of the scene picks the place with the given ref, in order. */
function rowMovePick(array $scene, array $refs): void
{
    foreach ($refs as $ticket => $ref) {
        $admission = $scene['admissions'][$ticket];
        $placeId = collect($scene['places'])->firstWhere('ref', $ref)->id;

        app(AssignPlaceToAdmission::class)->handle(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id), $admission, $placeId, AssignPlaceToAdmission::ACTOR_REGISTRANT, $admission->holder_user_id);
    }
}

function rowMove(array $scene, SeatRow $target, string $actorType = MoveRowClaim::ACTOR_OPERATOR, ?string $actorUserId = null): mixed
{
    return app(MoveRowClaim::class)->handle(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id), $target, $actorType, $actorUserId);
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

it('moves ten seats to eight: positions one to eight keep their pick, the holders at nine and ten are unpicked and told, the quota drops by two', function (): void {
    $ledger = rowMoveLedger();
    $scene = seatingRowTicket($this->brand, seats: 10, people: 6, min: 6, max: 10);
    $holders = [];

    foreach ($scene['admissions'] as $index => $admission) {
        $holder = rowMoveRecipient($this->brand->id);
        $admission->forceFill(['holder_user_id' => $holder->getKey()])->save();
        $scene['admissions'][$index] = $admission;
        $holders[] = $holder;
    }

    rowMovePick($scene, ['A-01', 'A-02', 'A-03', 'A-04', 'A-09', 'A-10']);
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 8, 'Reihe 2', prefix: 'B');

    $outcome = rowMove($scene, $target, actorUserId: (string) Str::ulid());

    [$a, $b, $c, $d, $e, $f] = array_map(fn ($admission): string => $admission->id, $scene['admissions']);
    $claim = ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id);

    expect(seatingRowBindings($scene['claim']->id))->toBe([
        'B-01' => $a, 'B-02' => $b, 'B-03' => $c, 'B-04' => $d,
        'B-05' => null, 'B-06' => null, 'B-07' => null, 'B-08' => null,
    ])
        ->and($outcome->unpickedAdmissionIds)->toBe([$e, $f])
        ->and($claim->seat_row_id)->toBe($target->id)
        ->and($claim->quantity)->toBe(8)
        ->and($claim->state)->toBe(ClaimState::Placed)
        ->and($claim->operator_changed_at)->not->toBeNull()
        ->and($ledger->calls)->toHaveCount(1)
        ->and($ledger->calls[0][2])->toBe(8)
        ->and(seatingClaimBookings($scene['claim']->id)->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed))->toBeTrue()
        ->and(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($scene['places'])->pluck('id'))->whereIn('state', BookingState::occupyingValues())->exists())->toBeFalse()
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->where('state', BookingState::Released)->pluck('resource_id')->unique())->toHaveCount(10);

    $told = MessageRecord::withoutBrandScope()->where('template_key', RowSeatMails::TEMPLATE_UNPICKED)->pluck('recipient_id')->unique()->sort()->values()->all();
    expect($told)->toBe(collect([$holders[4]->getKey(), $holders[5]->getKey()])->map(fn ($id): string => (string) $id)->sort()->values()->all());
});

it('rolls the whole move back when the quota cannot take a larger row', function (): void {
    rowMoveLedger(refuse: true);
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 2, max: 10);
    rowMovePick($scene, ['A-01', 'A-02']);
    $before = seatingRowBindings($scene['claim']->id);
    ['row' => $target, 'places' => $targetPlaces] = seatingRowOfPlaces($scene['plan'], $scene['type'], 6, 'Reihe 2', prefix: 'B');

    Event::fake([RowClaimMoved::class]);

    $errors = seatingRefusal(fn () => rowMove($scene, $target));

    expect($errors['seatRowId'][0])->toContain('no seats left for a larger row')
        ->and(seatingRowBindings($scene['claim']->id))->toBe($before)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->seat_row_id)->toBe($scene['row']->id)
        ->and(ResourceBooking::withoutBrandScope()->whereIn('resource_id', collect($targetPlaces)->pluck('id'))->exists())->toBeFalse();
    Event::assertDispatched(RowClaimMoved::class, fn (RowClaimMoved $event): bool => $event->outcome === RowClaimMoved::QUOTA_REFUSED);
});

it('lets the buyer switch to an empty row of the size range after confirmation and until the start, never for another event or a row in use', function (): void {
    rowMoveLedger();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, min: 4, max: 6);
    $buyer = $scene['buyerId'];
    ['row' => $tooSmall] = seatingRowOfPlaces($scene['plan'], $scene['type'], 3, 'Reihe 2', prefix: 'S');
    ['row' => $tooLarge] = seatingRowOfPlaces($scene['plan'], $scene['type'], 8, 'Reihe 3', prefix: 'L');
    ['row' => $taken, 'places' => $takenPlaces] = seatingRowOfPlaces($scene['plan'], $scene['type'], 5, 'Reihe 4', prefix: 'T');
    seatingOccupy($takenPlaces[0]);
    ['row' => $groupsOnly] = seatingRowOfPlaces($scene['plan'], $scene['type'], 5, 'Reihe 5', groupsOnly: true, prefix: 'G');

    expect(seatingRefusal(fn () => rowMove($scene, $tooSmall, MoveRowClaim::ACTOR_REGISTRANT, $buyer))['seatRowId'][0])->toContain('does not fit')
        ->and(seatingRefusal(fn () => rowMove($scene, $tooLarge, MoveRowClaim::ACTOR_REGISTRANT, $buyer))['seatRowId'][0])->toContain('does not fit')
        ->and(seatingRefusal(fn () => rowMove($scene, $taken, MoveRowClaim::ACTOR_REGISTRANT, $buyer))['seatRowId'][0])->toContain('not completely empty')
        ->and(seatingRefusal(fn () => rowMove($scene, $scene['row'], MoveRowClaim::ACTOR_REGISTRANT, $buyer))['seatRowId'][0])->toContain('already holds');

    $outcome = rowMove($scene, $groupsOnly, MoveRowClaim::ACTOR_REGISTRANT, $buyer);

    expect($outcome->seatRowId)->toBe($groupsOnly->id)
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->operator_changed_at)->toBeNull();

    $this->travelTo($scene['window']->starts_at->addMinute());
    ['row' => $later] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 6', prefix: 'X');

    expect(seatingRefusal(fn () => rowMove($scene, $later, MoveRowClaim::ACTOR_REGISTRANT, $buyer))['seatRowId'][0])->toContain('The event has started')
        ->and(rowMove($scene, $later, MoveRowClaim::ACTOR_OPERATOR, (string) Str::ulid())->seatRowId)->toBe($later->id);
});

it('does not let the buyer switch before the registration is confirmed', function (): void {
    rowMoveLedger();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2, confirm: false);
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');

    expect(seatingRefusal(fn () => rowMove($scene, $target, MoveRowClaim::ACTOR_REGISTRANT, $scene['buyerId']))['seatRowId'][0])->toContain('once your registration is confirmed');
});

it('lets the organiser leave the size range, down to the people and not below', function (): void {
    $ledger = rowMoveLedger();
    $scene = seatingRowTicket($this->brand, seats: 6, people: 3, min: 6, max: 8);
    ['row' => $belowPeople] = seatingRowOfPlaces($scene['plan'], $scene['type'], 2, 'Reihe 2', prefix: 'B');
    ['row' => $three] = seatingRowOfPlaces($scene['plan'], $scene['type'], 3, 'Reihe 3', prefix: 'C');

    expect(seatingRefusal(fn () => rowMove($scene, $belowPeople))['seatRowId'][0])->toContain('fewer seats than this ticket has people (3)');

    expect(rowMove($scene, $three)->seatCount)->toBe(3)
        ->and($ledger->calls[0][2])->toBe(3);
});

it('gives a row ticket without a row a row of its own', function (): void {
    $ledger = rowMoveLedger();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->update(['state' => BookingState::Released->value]);
    ResourceClaim::withoutBrandScope()->whereKey($scene['claim']->id)->update(['state' => ClaimState::Unplaced->value, 'seat_row_id' => null]);
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');

    $outcome = rowMove($scene, $target);

    expect($outcome->seatRowId)->toBe($target->id)
        ->and(seatingRowBindings($scene['claim']->id))->toBe(['B-01' => null, 'B-02' => null, 'B-03' => null, 'B-04' => null])
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->state)->toBe(ClaimState::Placed)
        ->and($ledger->calls)->toHaveCount(1);
});

it('records every move by actor and outcome', function (): void {
    rowMoveLedger();
    $scene = seatingRowTicket($this->brand, seats: 4, people: 1);
    ['row' => $target] = seatingRowOfPlaces($scene['plan'], $scene['type'], 4, 'Reihe 2', prefix: 'B');
    ['row' => $tooSmall] = seatingRowOfPlaces($scene['plan'], $scene['type'], 1, 'Reihe 3', prefix: 'C');

    rowMove($scene, $target, MoveRowClaim::ACTOR_REGISTRANT, $scene['buyerId']);
    seatingRefusal(fn () => rowMove($scene, $tooSmall));

    $metrics = seatingMetricsRendered();

    expect($metrics)->toContain('konventix_resource_row_moves_total{brand="'.$this->brand->slug.'",actor="registrant",outcome="moved"} 1')
        ->and($metrics)->toContain('konventix_resource_row_moves_total{brand="'.$this->brand->slug.'",actor="operator",outcome="refused"} 1');
});

it('swaps two holders crosswise for the organiser, and only for the organiser', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 3);
    rowMovePick($scene, ['A-01', 'A-03']);
    [$first, $second, $third] = $scene['admissions'];

    app(SwapRowSeats::class)->handle($scene['claim'], $first->id, $second->id, (string) Str::ulid());

    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => $second->id, 'A-02' => null, 'A-03' => $first->id, 'A-04' => null])
        ->and(seatingClaimBookings($scene['claim']->id))->toHaveCount(4);

    expect(seatingRefusal(fn () => app(SwapRowSeats::class)->handle($scene['claim'], $first->id, $third->id, (string) Str::ulid()))['admissionIds'][0])
        ->toContain('Both tickets need a seat');

    resourcesAssertDenied(SwapRowSeats::class, $scene['claim'], $first->id, $second->id, null);
});
