<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Competition\Models\AdmissionPresence;

function cancelledPresenceIssue(string $brandId, string $eventId, string $userId): string
{
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    event(new AdmissionIssued(
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brandId,
        role: 'attendee',
        holderUserId: $userId,
        issuedAt: now()->toIso8601String(),
        buyerUserId: $userId,
    ));
    event(new AdmissionCheckedIn(
        checkInId: (string) Str::ulid(),
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: $brandId,
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
    ));

    return $admissionId;
}

function cancelledPresenceEvent(string $brandId, string $eventId, string $admissionId, bool $remains): AdmissionCheckInCancelled
{
    return new AdmissionCheckInCancelled(
        checkInId: (string) Str::ulid(),
        admissionId: $admissionId,
        registrationId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brandId,
        deviceId: null,
        operatorUserId: null,
        remainsCheckedIn: $remains,
        scannedAt: now()->subMinute()->toIso8601String(),
        cancelledAt: now()->toIso8601String(),
    );
}

it('clears the door presence when the only check-in is undone', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();
    $admissionId = cancelledPresenceIssue($brand->id, $eventId, (string) Str::ulid());
    expect(AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->value('checked_in_at'))->not->toBeNull();

    event(cancelledPresenceEvent($brand->id, $eventId, $admissionId, remains: false));

    expect(AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->value('checked_in_at'))->toBeNull();
});

it('keeps the door presence while another check-in stands', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();
    $admissionId = cancelledPresenceIssue($brand->id, $eventId, (string) Str::ulid());

    event(cancelledPresenceEvent($brand->id, $eventId, $admissionId, remains: true));

    expect(AdmissionPresence::withoutBrandScope()->whereKey($admissionId)->value('checked_in_at'))->not->toBeNull();
});

it('does nothing while the module is off for the brand', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    event(cancelledPresenceEvent($brand->id, $eventId, (string) Str::ulid(), remains: false));

    expect(AdmissionPresence::withoutBrandScope()->count())->toBe(0);
});
