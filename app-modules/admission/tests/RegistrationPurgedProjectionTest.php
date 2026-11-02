<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Models\AdmissionRegistrationSeat;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Resources\Events\ResourceBookingConfirmed;

/**
 * D-CHK-06: Registration deleted an abandoned checkout; Admission's two read
 * models keyed on the registration go with it, the neighbours stay. Rows come
 * from emitted events, as in `RegistrationSummaryProjectionTest`.
 */
function purgedProjectionRow(string $brandId, string $registrationId): void
{
    event(new RegistrationConfirmed(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brandId,
        registrantUserId: (string) Str::ulid(),
        confirmedAt: now()->toIso8601String(),
        grants: [],
        registrationTypeName: 'Weekend Pass',
    ));

    event(new ResourceBookingConfirmed(
        bookingId: (string) Str::ulid(),
        resourceId: (string) Str::ulid(),
        brandId: $brandId,
        holderType: 'registration',
        holderId: $registrationId,
        registrationId: $registrationId,
        quantity: 1,
        startsAt: now()->toIso8601String(),
        endsAt: now()->addDay()->toIso8601String(),
        confirmedAt: now()->toIso8601String(),
        eventId: (string) Str::ulid(),
        resourceTypeId: (string) Str::ulid(),
        claimId: (string) Str::ulid(),
        label: 'Row A, seat 1',
        ref: 'A-01',
        admissionId: null,
        resourceTypeName: 'Premium',
    ));
}

it('drops the summary and the seat rows of a purged registration and leaves the others', function (): void {
    $brand = $this->withBrand();
    $purged = (string) Str::ulid();
    $kept = (string) Str::ulid();
    purgedProjectionRow($brand->id, $purged);
    purgedProjectionRow($brand->id, $kept);

    expect(RegistrationSummary::query()->count())->toBe(2)
        ->and(AdmissionRegistrationSeat::query()->count())->toBe(2);

    event(new RegistrationPurged($purged, $brand->id, (string) Str::ulid(), now()->toIso8601String()));

    expect(RegistrationSummary::query()->pluck('registration_id')->all())->toBe([$kept])
        ->and(AdmissionRegistrationSeat::query()->pluck('registration_id')->all())->toBe([$kept]);
});

it('does not fail on a registration it never projected', function (): void {
    $brand = $this->withBrand();

    event(new RegistrationPurged((string) Str::ulid(), $brand->id, (string) Str::ulid(), now()->toIso8601String()));

    expect(RegistrationSummary::query()->count())->toBe(0);
});
