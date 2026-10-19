<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Resources\Actions\ConfirmResourceBooking;
use Konventix\Resources\Actions\CreateSeatClaims;
use Konventix\Resources\Actions\ExpireResourceHolds;
use Konventix\Resources\Actions\FulfilResourceClaims;
use Konventix\Resources\Actions\HoldResourceBooking;
use Konventix\Resources\Actions\ReduceSeatClaim;
use Konventix\Resources\Actions\ReleaseBookingsForRegistration;
use Konventix\Resources\Actions\ReleaseResourceBooking;
use Konventix\Resources\Actions\ReleaseSeatClaims;
use Konventix\Resources\Actions\ShiftEventBookings;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\SeatClaimCreated;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

use function Pest\Laravel\travelTo;

/**
 * ADR-0015 step 3, R7 and addendum §2.4: the inner Actions of Resources admit
 * only a named system actor, and every listener and command that reaches them
 * runs under its own name.
 */
dataset('resources system-only actions', [
    'hold' => HoldResourceBooking::class,
    'confirm' => ConfirmResourceBooking::class,
    'release' => ReleaseResourceBooking::class,
    'create claims' => CreateSeatClaims::class,
    'fulfil claims' => FulfilResourceClaims::class,
    'release claims' => ReleaseSeatClaims::class,
    'release for registration' => ReleaseBookingsForRegistration::class,
    'reduce claim' => ReduceSeatClaim::class,
    'shift bookings' => ShiftEventBookings::class,
    'expire holds' => ExpireResourceHolds::class,
]);

it('refuses a signed-in person every system-only action, audited and logged', function (string $action): void {
    $this->withBrand();

    resourcesAssertDenied($action);
})->with('resources system-only actions');

it('lets a named system actor run the system-only actions that need no row', function (): void {
    $this->withBrand();
    $system = app(ActionDispatcher::class)->as(Actor::system('resources:test'));

    expect($system->dispatch(ExpireResourceHolds::class))->toBe(0)
        ->and($system->dispatch(ReleaseSeatClaims::class, (string) Str::ulid(), ReleaseSeatClaims::REASON_CANCELLED))->toBe([])
        ->and($system->dispatch(ReleaseBookingsForRegistration::class, registrationId: (string) Str::ulid(), to: BookingState::Cancelled, reason: ReleaseBookingsForRegistration::REASON_REGISTRATION_CANCELLED))->toBe([])
        ->and($system->dispatch(ReduceSeatClaim::class, registrationId: (string) Str::ulid(), reductionId: (string) Str::ulid(), removedSeats: 1))->toBe([])
        ->and($system->dispatch(CreateSeatClaims::class, registrationId: (string) Str::ulid(), eventId: (string) Str::ulid(), brandId: (string) Str::ulid(), registrantUserId: null, grants: []))->toBe([])
        ->and($system->dispatch(FulfilResourceClaims::class, registrationId: (string) Str::ulid(), eventId: (string) Str::ulid(), brandId: (string) Str::ulid(), grants: []))->toBe([]);
});

it('lets a named system actor hold, confirm and release a booking', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $brand->id);
    $place = seatingPublishedResource(seatingUnitType($eventId), 'A-01');
    $system = app(ActionDispatcher::class)->as(Actor::system('resources:test'));

    $held = $system->dispatch(
        HoldResourceBooking::class,
        resource: $place,
        holderType: ResourceBooking::HOLDER_REGISTRATION,
        holderId: (string) Str::ulid(),
        startsAt: $window->starts_at,
        endsAt: $window->ends_at,
    );
    $heldState = $held->state;
    $confirmed = $system->dispatch(ConfirmResourceBooking::class, $held);
    $confirmedState = $confirmed->state;
    $released = $system->dispatch(ReleaseResourceBooking::class, $confirmed, BookingState::Released, 'test');

    // The Actions return the same model instance, so each state is read as it happens.
    expect($heldState)->toBe(BookingState::Held)
        ->and($confirmedState)->toBe(BookingState::Confirmed)
        ->and($released->state)->toBe(BookingState::Released);
});

it('moves bookings with the window for a named system actor', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $brand->id, '2027-07-01 09:00:00', '2027-07-03 18:00:00', 'Europe/Berlin', 'SX', 'sx-'.Str::lower(Str::random(4)));
    ['places' => $places] = seatingPublishedPlan($eventId, seatingUnitType($eventId), 1);
    $booking = seatingBooking($places[0], $window, (string) Str::ulid());

    $moved = app(ActionDispatcher::class)->as(Actor::system('resources:test'))->dispatch(
        ShiftEventBookings::class,
        $brand->id,
        $eventId,
        $window->starts_at,
        $window->ends_at,
        '2027-08-05 08:00:00',
        '2027-08-07 14:00:00',
    );

    expect($moved)->toBe(1)
        ->and($booking->fresh()->starts_at->utc()->format('Y-m-d H:i:s'))->toBe('2027-08-05 08:00:00');
});

it('runs the claim fulfilment listeners as resources:claim-fulfilment and announces the claim as that actor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $announced = [];
    Event::listen(SeatClaimCreated::class, function () use (&$announced): void {
        $announced[] = app(ActorContext::class)->current()?->id;
    });

    $writers = resourcesActorsWriting(['resource_claims'], fn () => seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id])]));

    expect($writers)->toBe(['resources:claim-fulfilment'])
        ->and($announced)->toBe(['resources:claim-fulfilment']);
});

it('fulfils resource-claim grants as resources:claim-fulfilment', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $brand->id);
    $type = seatingUnitType($eventId);
    seatingPublishedResource($type, 'Booth 1');

    $writers = resourcesActorsWriting(['resource_bookings'], fn () => seatingConfirmRegistration($eventId, $brand->id, [seatingClaimGrant($type->id)]));

    expect($writers)->toBe(['resources:claim-fulfilment']);
});

it('fulfils an amendment as resources:claim-fulfilment', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $registrationId = (string) Str::ulid();

    $writers = resourcesActorsWriting(['resource_claims'], fn () => seatingAmend($eventId, $brand->id, $registrationId, [seatingGrantPayload([$type->id])]));

    expect($writers)->toBe(['resources:claim-fulfilment']);
});

it('fulfils a registration awaiting a deferred settlement as resources:claim-fulfilment', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();

    $writers = resourcesActorsWriting(['resource_claims'], fn () => event(new RegistrationAwaitingDeferredSettlement(
        registrationId: (string) Str::ulid(),
        brandId: $brand->id,
        eventId: $eventId,
        registrationTypeId: (string) Str::ulid(),
        registrantUserId: (string) Str::ulid(),
        provider: 'on_site',
        grants: [seatingGrantPayload([$type->id])],
        awaitingSince: now()->toIso8601String(),
    )));

    expect($writers)->toBe(['resources:claim-fulfilment']);
});

it('releases bookings and claims of a cancelled or rejected registration as resources:registration-release', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $brand->id);
    $type = seatingUnitType($eventId);
    $cancelled = (string) Str::ulid();
    $rejected = (string) Str::ulid();

    foreach ([$cancelled, $rejected] as $registrationId) {
        seatingHold(seatingPublishedResource($type, 'R-'.Str::lower(Str::random(4))), $window, $registrationId);
        seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id]);
    }

    $afterCancel = resourcesActorsWriting(['resource_bookings', 'resource_claims'], fn () => seatingCancelRegistration($cancelled));
    $afterReject = resourcesActorsWriting(['resource_bookings', 'resource_claims'], fn () => seatingRejectRegistration($rejected));

    expect($afterCancel)->toBe(['resources:registration-release'])
        ->and($afterReject)->toBe(['resources:registration-release']);
});

it('shrinks a claim on a quantity reduction as resources:claim-reduction', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    ['places' => $places] = seatingPublishedPlan($eventId, $type, 2);
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 2, ClaimState::Placed);
    seatingBooking($places[0], $window, $registrationId, $claim);
    seatingBooking($places[1], $window, $registrationId, $claim);

    $writers = resourcesActorsWriting(['resource_bookings', 'resource_claims'], fn () => event(new RegistrationQuantityReduced(
        registrationId: $registrationId,
        reductionId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->id,
        registrantUserId: (string) Str::ulid(),
        removedUnits: 1,
        previousQuantity: 2,
        newQuantity: 1,
        removedGrants: [[
            'kind' => 'seating',
            'role' => 'seat',
            'quantity' => 1,
            'resource_type_id' => null,
            'resource_type_ids' => [$type->id],
            'seating_mode' => 'pick',
        ]],
        reasonCode: 'registrant-request',
        reducedByUserId: null,
        reducedAt: now()->toIso8601String(),
    )));

    expect($writers)->toBe(['resources:claim-reduction']);
});

it('releases the booking of a revoked admission as resources:admission-revoked', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    ['places' => $places] = seatingPublishedPlan($eventId, $type, 1);
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id]);
    $admission = seatingAdmission($registrationId, $eventId);
    seatingBooking($places[0], $window, $registrationId, $claim)->forceFill(['admission_id' => $admission->id])->save();

    $writers = resourcesActorsWriting(['resource_bookings'], fn () => event(new AdmissionRevoked(
        admissionId: $admission->id,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brand->id,
        revokedByUserId: null,
        reasonCode: 'registration_cancelled',
        revokedAt: now()->toIso8601String(),
    )));

    expect($writers)->toBe(['resources:admission-revoked']);
});

it('shifts bookings on a reschedule as resources:event-reschedule', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $brand->id, '2027-07-01 09:00:00', '2027-07-03 18:00:00', 'Europe/Berlin', 'SX', 'sx-'.Str::lower(Str::random(4)));
    $window = ResourceEventWindow::forEvent($brand->id, $eventId);
    ['places' => $places] = seatingPublishedPlan($eventId, seatingUnitType($eventId), 1);
    seatingBooking($places[0], $window, (string) Str::ulid());

    $writers = resourcesActorsWriting(['resource_bookings'], fn () => event(new EventRescheduled(
        eventId: $eventId,
        startsAt: '2027-08-05 10:00:00',
        endsAt: '2027-08-07 16:00:00',
        timezone: 'Europe/Berlin',
        brandId: $brand->id,
    )));

    expect($writers)->toBe(['resources:event-reschedule']);
});

it('sweeps lapsed holds as resources:hold-expiry', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $brand->id);
    $type = seatingUnitType($eventId);
    $lapsed = seatingHold(seatingPublishedResource($type, 'A-01'), $window);

    travelTo(now()->addMinutes(31));

    $writers = resourcesActorsWriting(['resource_bookings'], fn () => Artisan::call('resources:expire-holds'));

    expect($writers)->toBe(['resources:hold-expiry'])
        ->and($lapsed->fresh()->state)->toBe(BookingState::Expired);
});
