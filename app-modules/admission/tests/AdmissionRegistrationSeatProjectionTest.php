<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\AdmissionRegistrationSeat;
use Konventix\Admission\Models\AdmissionSeat;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Events\ResourceBookingStanding;

/**
 * `admission_registration_seats` (#103): a seat placed on a registration
 * claim without a ticket binding (pick before binding, "+1 Tisch" extras) is
 * projected per booking from Resources' confirmed event, gone with its own
 * release, and never touches the per-ticket projection.
 */
const REGISTRATION_SEAT_EVENT = '01JEVENT0000000000000000AA';

function registrationSeatConfirmed(string $brandId, string $registrationId, string $bookingId, ?string $ref = 'A-01', ?string $admissionId = null, ?string $typeId = null): ResourceBookingConfirmed
{
    return new ResourceBookingConfirmed(
        bookingId: $bookingId,
        resourceId: (string) Str::ulid(),
        brandId: $brandId,
        holderType: 'registration',
        holderId: $registrationId,
        registrationId: $registrationId,
        quantity: 1,
        startsAt: now()->toIso8601String(),
        endsAt: now()->addDay()->toIso8601String(),
        confirmedAt: now()->toIso8601String(),
        eventId: REGISTRATION_SEAT_EVENT,
        resourceTypeId: $typeId ?? (string) Str::ulid(),
        claimId: (string) Str::ulid(),
        label: 'Row A, seat 1',
        ref: $ref,
        admissionId: $admissionId,
        resourceTypeName: 'Premium',
    );
}

function registrationSeatReleased(ResourceBookingConfirmed $confirmed): ResourceBookingReleased
{
    return new ResourceBookingReleased(
        bookingId: $confirmed->bookingId,
        resourceId: $confirmed->resourceId,
        brandId: $confirmed->brandId,
        holderType: $confirmed->holderType,
        holderId: $confirmed->holderId,
        reason: 'released',
        releasedAt: now()->toIso8601String(),
        eventId: $confirmed->eventId,
        resourceTypeId: $confirmed->resourceTypeId,
        registrationId: $confirmed->registrationId,
        claimId: $confirmed->claimId,
        label: $confirmed->label,
        ref: $confirmed->ref,
        admissionId: $confirmed->admissionId,
        resourceTypeName: $confirmed->resourceTypeName,
    );
}

it('projects an unbound registration booking per booking and removes it on its own release', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();

    $first = registrationSeatConfirmed($brand->id, $registrationId, (string) Str::ulid(), 'A-01');
    $second = registrationSeatConfirmed($brand->id, $registrationId, (string) Str::ulid(), 'A-02');
    event($first);
    event($second);
    event($first); // idempotent

    $rows = AdmissionRegistrationSeat::query()->where('registration_id', $registrationId)->orderBy('place_ref')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->place_label)->toBe('A-01')
        ->and($rows[0]->event_id)->toBe(REGISTRATION_SEAT_EVENT)
        ->and($rows[0]->resource_type_name)->toBe('Premium')
        ->and(AdmissionSeat::query()->count())->toBe(0);

    event(registrationSeatReleased($first));

    expect(AdmissionRegistrationSeat::query()->where('registration_id', $registrationId)->pluck('place_ref')->all())->toBe(['A-02']);
});

it('keeps ticket-bound bookings out of the registration projection and ignores operator bookings', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();

    event(registrationSeatConfirmed($brand->id, $registrationId, (string) Str::ulid(), 'B-01', (string) Str::ulid()));
    $operator = registrationSeatConfirmed($brand->id, $registrationId, (string) Str::ulid(), 'B-02');
    event(new ResourceBookingConfirmed(...array_merge((array) $operator, ['registrationId' => null])));

    expect(AdmissionRegistrationSeat::query()->count())->toBe(0)
        ->and(AdmissionSeat::query()->count())->toBe(1);
});

it('projects the standing replay event into both read models', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $admissionId = (string) Str::ulid();

    $unbound = registrationSeatConfirmed($brand->id, $registrationId, (string) Str::ulid(), 'C-01');
    $bound = registrationSeatConfirmed($brand->id, $registrationId, (string) Str::ulid(), 'C-02', $admissionId);

    foreach ([$unbound, $bound] as $confirmed) {
        event(new ResourceBookingStanding(...(array) $confirmed));
    }

    expect(AdmissionRegistrationSeat::query()->pluck('place_ref')->all())->toBe(['C-01'])
        ->and(AdmissionSeat::query()->where('admission_id', $admissionId)->value('place_ref'))->toBe('C-02');
});

it('leaves no registration row behind when the same booking is confirmed ticket-bound', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $bookingId = (string) Str::ulid();
    $admissionId = (string) Str::ulid();

    event(registrationSeatConfirmed($brand->id, $registrationId, $bookingId, 'D-01'));
    expect(AdmissionRegistrationSeat::query()->where('booking_id', $bookingId)->count())->toBe(1);

    event(registrationSeatConfirmed($brand->id, $registrationId, $bookingId, 'D-01', $admissionId));

    expect(AdmissionRegistrationSeat::query()->where('booking_id', $bookingId)->exists())->toBeFalse()
        ->and(AdmissionSeat::query()->where('admission_id', $admissionId)->where('booking_id', $bookingId)->exists())->toBeTrue();
});
