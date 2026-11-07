<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Commerce\Models\CheckedInAdmission;

/**
 * An undone door check-in stops blocking a refund (ADR-0037, D-COM-15) — but
 * only once nothing else backs the entry.
 */
function checkInCancelledProject(string $brandId, string $admissionId, string $registrationId): void
{
    event(new AdmissionCheckedIn(
        checkInId: (string) Str::ulid(),
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: (string) Str::ulid(),
        brandId: $brandId,
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
    ));
}

function checkInCancelledEvent(string $brandId, string $admissionId, string $registrationId, bool $remains): AdmissionCheckInCancelled
{
    return new AdmissionCheckInCancelled(
        checkInId: (string) Str::ulid(),
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: (string) Str::ulid(),
        brandId: $brandId,
        deviceId: null,
        operatorUserId: null,
        remainsCheckedIn: $remains,
        scannedAt: now()->subMinute()->toIso8601String(),
        cancelledAt: now()->toIso8601String(),
    );
}

it('removes the refund block when the only check-in is undone', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();
    checkInCancelledProject($brand->id, $admissionId, $registrationId);
    expect(CheckedInAdmission::registrationHasCheckIn($brand->id, $registrationId))->toBeTrue();

    event(checkInCancelledEvent($brand->id, $admissionId, $registrationId, remains: false));

    // Derivation: one projected row, deleted because nothing else backs the entry.
    expect(CheckedInAdmission::registrationHasCheckIn($brand->id, $registrationId))->toBeFalse();
});

it('keeps the refund block while another check-in of the admission stands', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();
    checkInCancelledProject($brand->id, $admissionId, $registrationId);

    event(checkInCancelledEvent($brand->id, $admissionId, $registrationId, remains: true));

    expect(CheckedInAdmission::countForRegistration($brand->id, $registrationId))->toBe(1);
});

it('leaves other admissions of the same registration alone', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();
    checkInCancelledProject($brand->id, $a, $registrationId);
    checkInCancelledProject($brand->id, $b, $registrationId);

    event(checkInCancelledEvent($brand->id, $a, $registrationId, remains: false));

    // Derivation: two admissions projected, one unwound => 1 left.
    expect(CheckedInAdmission::countForRegistration($brand->id, $registrationId))->toBe(1);
});

// #720: the rebuild path for a check-in the live event never delivered.
it('rebuilds a missing check-in from the ownership announcement, keeping the earliest scan', function (): void {
    $brand = $this->withBrand();
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    $announce = fn (?string $firstCheckedInAt, ?string $registration = null) => event(new AdmissionOwnershipAnnounced(
        admissionId: $admissionId,
        registrationId: $registration ?? $registrationId,
        eventId: (string) Str::ulid(),
        brandId: $brand->id,
        holderUserId: null,
        buyerUserId: null,
        state: 'assigned',
        firstCheckedInAt: $firstCheckedInAt,
    ));

    $announce(null);
    expect(CheckedInAdmission::withoutBrandScope()->count())->toBe(0);

    $announce('2026-11-20T17:00:00+00:00');
    $announce('2026-11-20T18:00:00+00:00');
    $announce('2026-11-20T16:30:00+00:00');

    $rows = CheckedInAdmission::withoutBrandScope()->where('admission_id', $admissionId)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->registration_id)->toBe($registrationId)
        ->and($rows->first()->first_checked_in_at->utc()->toDateTimeString())->toBe('2026-11-20 16:30:00');
});
