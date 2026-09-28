<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Staffing\Events\AssignmentReleased;

/**
 * The reverse of D-STF-01's contract (#130, #134): a released assignment
 * takes its crew badge with it. Exactly that assignment's admission is
 * revoked, once, with a delta entry for the door devices.
 */
it('revokes exactly the crew admission of the released assignment and writes the delta', function (): void {
    Event::fake([AdmissionRevoked::class]);
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $a = app(IssueCrewAdmission::class)->handle('asg-a', $eventId, $brand->getKey(), $userId, 'crew');
    $b = app(IssueCrewAdmission::class)->handle('asg-b', $eventId, $brand->getKey(), $userId, 'crew');

    event(new AssignmentReleased('asg-a', 'shift-1', $eventId, $brand->getKey(), $userId, 'released', now()->toIso8601String()));
    event(new AssignmentReleased('asg-a', 'shift-1', $eventId, $brand->getKey(), $userId, 'released', now()->toIso8601String()));

    expect($a->refresh()->state)->toBe(AdmissionState::Revoked)
        ->and($b->refresh()->state)->toBe(AdmissionState::Assigned)
        ->and(EntranceDeltaEntry::withoutBrandScope()->where('admission_id', $a->id)->where('kind', EntranceDeltaEntry::KIND_REVOKED)->count())->toBe(1);
    Event::assertDispatchedTimes(AdmissionRevoked::class, 1);
    Event::assertDispatched(AdmissionRevoked::class, fn (AdmissionRevoked $e): bool => $e->reasonCode === 'assignment_released' && $e->registrationId === null);
});
