<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\PlaceState;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\ComputePlanAvailability;
use Konventix\Resources\Support\EligiblePlaces;

/**
 * Seats inside a row ticket's row (#613, ADR-0090, design §7.1/§7.2,
 * D-RES-12): a holder picks, moves and gives up only inside the row, the row
 * never has a free place, the buyer does not pick for another holder, singles
 * stay out of groups-only and booked rows, and no path frees a place of the
 * row — the re-pick and the CLI refuse, the console reseat stays inside the
 * row, a release or a revocation unbinds.
 *
 * Helpers prefixed `rowPick*` (Pest helpers are process-global).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

function rowPickAction(): AssignPlaceToAdmission
{
    return app(AssignPlaceToAdmission::class);
}

function rowPickAs(array $scene, int $ticket, ?string $ref): ?ResourceBooking
{
    $admission = $scene['admissions'][$ticket];
    $placeId = $ref === null ? null : collect($scene['places'])->firstWhere('ref', $ref)?->id;

    return rowPickAction()->handle(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id), $admission, $placeId, AssignPlaceToAdmission::ACTOR_REGISTRANT, $admission->holder_user_id);
}

/** The row keeps every place: one occupying booking per place, whatever the picks. */
function rowPickExpectWholeRow(array $scene): void
{
    $bookings = seatingClaimBookings($scene['claim']->id);

    expect($bookings)->toHaveCount(count($scene['places']))
        ->and($bookings->pluck('resource_id')->sort()->values()->all())->toBe(collect($scene['places'])->pluck('id')->sort()->values()->all())
        ->and($bookings->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed))->toBeTrue();
}

it('lets a holder pick an unbound place of the row, move to another and give it up, the row never losing a place', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    [$first] = $scene['admissions'];

    Event::fake([SeatClaimPlaced::class]);

    $picked = rowPickAs($scene, 0, 'A-02');

    expect($picked?->admission_id)->toBe($first->id)
        ->and($picked->state)->toBe(BookingState::Confirmed)
        ->and(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => $first->id, 'A-03' => null, 'A-04' => null]);
    rowPickExpectWholeRow($scene);
    Event::assertDispatched(SeatClaimPlaced::class);

    rowPickAs($scene, 0, 'A-04');

    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => null, 'A-03' => null, 'A-04' => $first->id]);
    rowPickExpectWholeRow($scene);

    rowPickAs($scene, 0, null);

    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => null, 'A-03' => null, 'A-04' => null])
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->state)->toBe(ClaimState::Placed);
    rowPickExpectWholeRow($scene);
});

it('answers a pick of the holder\'s own place with that seat and changes nothing', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    $first = rowPickAs($scene, 0, 'A-01');

    $again = rowPickAs($scene, 0, 'A-01');

    expect($again?->id)->toBe($first?->id);
    rowPickExpectWholeRow($scene);
});

it('refuses a place another holder of the row sits on — the swap is the organiser\'s', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    rowPickAs($scene, 0, 'A-01');

    $errors = seatingRefusal(fn () => rowPickAs($scene, 1, 'A-01'));

    expect($errors['placeIds'][0])->toContain('another holder');
    rowPickExpectWholeRow($scene);
});

it('refuses a place outside the row, even a free one of the ticket\'s category', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    $outside = seatingPlaceRow($scene['plan'], $scene['type'], 'Z-01');

    $errors = seatingRefusal(fn () => rowPickAction()->handle($scene['claim'], $scene['admissions'][0], $outside->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $scene['admissions'][0]->holder_user_id));

    expect($errors['placeIds'][0])->toContain('not in your row')
        ->and(ResourceBooking::withoutBrandScope()->where('resource_id', $outside->id)->exists())->toBeFalse();
});

it('does not let the buyer pick for another holder, nor anybody for a ticket not handed out', function (): void {
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1, buyerId: (string) $buyer->getKey());
    $admission = $scene['admissions'][0];
    $placeId = $scene['places'][0]->id;

    expect(rowPickAction()->authorize(Actor::fromPrincipal($buyer), $scene['claim'], $admission, $placeId, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $buyer->getKey()))->toBeFalse();

    $errors = seatingRefusal(fn () => rowPickAction()->handle($scene['claim'], $admission, $placeId, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $buyer->getKey()));
    expect($errors['placeIds'][0])->toContain('Only the holder');

    $unassigned = seatingAdmission($scene['registrationId'], $scene['eventId'], null, (string) $buyer->getKey());
    $errors = seatingRefusal(fn () => rowPickAction()->handle($scene['claim'], $unassigned, $placeId, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $buyer->getKey()));
    expect($errors['placeIds'][0])->toContain('Hand the ticket out first');
});

it('lets the buyer pick for a ticket they hold themselves', function (): void {
    $buyer = User::factory()->create();
    $scene = seatingRowTicket($this->brand, seats: 3, people: 0, buyerId: (string) $buyer->getKey());
    $own = seatingAdmission($scene['registrationId'], $scene['eventId'], (string) $buyer->getKey(), (string) $buyer->getKey());

    expect(rowPickAction()->authorize(Actor::fromPrincipal($buyer), $scene['claim'], $own, $scene['places'][0]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $buyer->getKey()))->toBeTrue()
        ->and(rowPickAction()->handle($scene['claim'], $own, $scene['places'][0]->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, (string) $buyer->getKey())?->admission_id)->toBe($own->id);
});

it('keeps singles out of a groups-only row and out of a booked row, and the row claim inside its own', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    ['places' => $groupsOnly] = seatingRowOfPlaces($scene['plan'], $scene['type'], 3, 'Reihe 2', groupsOnly: true, prefix: 'G');
    ['places' => $open] = seatingRowOfPlaces($scene['plan'], $scene['type'], 3, 'Reihe 3', prefix: 'O');
    $loose = seatingPlaceRow($scene['plan'], $scene['type'], 'L-01');
    $single = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id], 1);

    $eligible = app(EligiblePlaces::class)->forClaim($single)->keys()->all();

    expect($eligible)->toContain($loose->id, $open[0]->id)
        ->not->toContain($groupsOnly[0]->id, $scene['places'][0]->id);

    $errors = seatingRefusal(fn () => app(AssignPlacesToRegistration::class)->handle($single, [$groupsOnly[0]->id], AssignPlacesToRegistration::ACTOR_OPERATOR, null));
    expect($errors['placeIds'][0])->toContain('not available');

    expect(app(EligiblePlaces::class)->forClaim($scene['claim'])->keys()->sort()->values()->all())
        ->toBe(collect($scene['places'])->pluck('id')->sort()->values()->all());
});

it('reads the row for the holder\'s picker: their seat mine, unbound places free, another holder\'s booked, the rest unavailable', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    $outside = seatingPlaceRow($scene['plan'], $scene['type'], 'Z-01');
    rowPickAs($scene, 0, 'A-01');
    rowPickAs($scene, 1, 'A-02');
    $claim = ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id);

    $places = app(ComputePlanAvailability::class)->handle($claim, $scene['admissions'][0])->places;

    expect($places[$scene['places'][0]->id])->toBe(PlaceState::Mine)
        ->and($places[$scene['places'][1]->id])->toBe(PlaceState::Booked)
        ->and($places[$scene['places'][2]->id])->toBe(PlaceState::Free)
        ->and($places[$outside->id])->toBe(PlaceState::Unavailable);

    $single = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id], 1);
    ['places' => $groupsOnly] = seatingRowOfPlaces($scene['plan'], $scene['type'], 2, 'Reihe 9', groupsOnly: true, prefix: 'G');
    cache()->flush();
    $forSingle = app(ComputePlanAvailability::class)->handle($single)->places;

    expect($forSingle[$groupsOnly[0]->id])->toBe(PlaceState::GroupsReserved)
        ->and($forSingle[$outside->id])->toBe(PlaceState::Free)
        ->and($forSingle[$scene['places'][2]->id])->toBe(PlaceState::RowReserved);
});

it('refuses the registration-level re-pick of a row ticket, so the CLI cannot unseat the row', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    rowPickAs($scene, 0, 'A-01');

    $errors = seatingRefusal(fn () => app(AssignPlacesToRegistration::class)->handle($scene['claim'], [$scene['places'][2]->id], AssignPlacesToRegistration::ACTOR_OPERATOR, null));

    expect($errors['placeIds'][0])->toContain('not re-picked')
        ->and(seatingRowBindings($scene['claim']->id)['A-01'])->toBe($scene['admissions'][0]->id);
    rowPickExpectWholeRow($scene);
});

it('moves a holder\'s seat only inside the row on the console, and unbinds instead of releasing', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 2);
    $seat = rowPickAs($scene, 0, 'A-01');
    rowPickAs($scene, 1, 'A-02');
    $outside = seatingPlaceRow($scene['plan'], $scene['type'], 'Z-01');
    $operatorId = (string) Str::ulid();

    $errors = seatingRefusal(fn () => app(TransferResourceBooking::class)->handle($seat, $outside, $operatorId));
    expect($errors['placeIds'][0])->toContain('only inside its row');

    $errors = seatingRefusal(fn () => app(TransferResourceBooking::class)->handle($seat, $scene['places'][1], $operatorId));
    expect($errors['placeIds'][0])->toContain('another holder');

    $moved = app(TransferResourceBooking::class)->handle($seat, $scene['places'][2], $operatorId);

    expect($moved->admission_id)->toBe($scene['admissions'][0]->id)
        ->and(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => $scene['admissions'][1]->id, 'A-03' => $scene['admissions'][0]->id])
        ->and(ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id)->operator_changed_at)->not->toBeNull();
    rowPickExpectWholeRow($scene);

    $current = ResourceBooking::withoutBrandScope()->where('admission_id', $scene['admissions'][0]->id)->whereIn('state', BookingState::occupyingValues())->firstOrFail();
    app(ReleaseSeatForOperator::class)->handle($current, $operatorId);

    expect(seatingRowBindings($scene['claim']->id)['A-03'])->toBeNull();
    rowPickExpectWholeRow($scene);

    $unbound = ResourceBooking::withoutBrandScope()->where('claim_id', $scene['claim']->id)->whereNull('admission_id')->whereIn('state', BookingState::occupyingValues())->firstOrFail();
    $errors = seatingRefusal(fn () => app(ReleaseSeatForOperator::class)->handle($unbound, $operatorId));
    expect($errors['placeIds'][0])->toContain('belongs to the row');
    rowPickExpectWholeRow($scene);
});

it('lets the organiser seat, trade and clear holders in one placement without ever freeing a place of the row', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 4, people: 2);
    [$first, $second] = $scene['admissions'];
    $operatorId = (string) Str::ulid();
    $place = fn (array $rows, array $release = []) => app(PlaceClaimForOperator::class)->handle(
        ResourceClaim::withoutBrandScope()->findOrFail($scene['claim']->id),
        OperatorPlacementData::from(['assignments' => $rows, 'releaseAdmissionIds' => $release]),
        $operatorId,
    );

    $place([
        ['admissionId' => $first->id, 'placeId' => $scene['places'][0]->id],
        ['admissionId' => $second->id, 'placeId' => $scene['places'][1]->id],
    ]);
    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => $first->id, 'A-02' => $second->id, 'A-03' => null, 'A-04' => null]);

    // The two trade seats in one save; the unbound rows the dialog may send are ignored.
    $place([
        ['admissionId' => $first->id, 'placeId' => $scene['places'][1]->id],
        ['admissionId' => $second->id, 'placeId' => $scene['places'][0]->id],
        ['admissionId' => null, 'placeId' => $scene['places'][3]->id],
    ]);
    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => $second->id, 'A-02' => $first->id, 'A-03' => null, 'A-04' => null]);
    rowPickExpectWholeRow($scene);

    $place([['admissionId' => $first->id, 'placeId' => $scene['places'][1]->id]], [$second->id]);
    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => $first->id, 'A-03' => null, 'A-04' => null]);
    rowPickExpectWholeRow($scene);

    $outside = seatingPlaceRow($scene['plan'], $scene['type'], 'Z-01');
    $errors = seatingRefusal(fn () => $place([['admissionId' => $second->id, 'placeId' => $outside->id]]));
    expect($errors['placeIds'][0])->toContain('only inside its row');
    rowPickExpectWholeRow($scene);
});

it('gives a revoked ticket\'s seat back to the row, not to the hall', function (): void {
    $scene = seatingRowTicket($this->brand, seats: 3, people: 1);
    rowPickAs($scene, 0, 'A-02');
    ResourceAdmission::withoutBrandScope()->whereKey($scene['admissions'][0]->id)->update(['state' => ResourceAdmission::STATE_REVOKED]);

    event(new AdmissionRevoked(
        admissionId: $scene['admissions'][0]->id,
        registrationId: $scene['registrationId'],
        eventId: $scene['eventId'],
        brandId: $this->brand->id,
        revokedByUserId: null,
        reasonCode: 'test',
        revokedAt: now()->toIso8601String(),
    ));

    expect(seatingRowBindings($scene['claim']->id))->toBe(['A-01' => null, 'A-02' => null, 'A-03' => null]);
    rowPickExpectWholeRow($scene);
});
