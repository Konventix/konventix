<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Staffing\Actions\AssignShiftRole;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\ConfirmAssignment;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeclineAssignment;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Actions\UpdateShift;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftUnderstaffed;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferMembership;

/**
 * Lead-side roster actions (#130): direct assignment, decline, the
 * one-slot-per-shift guard, after-commit dispatch and the audit trail.
 */
it('assigns directly as accepted on an approval team and stamps the lead', function (): void {
    Event::fake([AssignmentAccepted::class, RosterActionRecorded::class]);
    $this->withBrand();
    $role = staffingTestRole(requiresApproval: true, headcount: 1);
    $lead = (string) Str::ulid();
    $person = (string) Str::ulid();
    StafferMembership::query()->create(['user_id' => $person]);

    $assignment = app(AssignShiftRole::class)->handle($role, $person, $lead);

    expect($assignment->state)->toBe(AssignmentState::Accepted)
        ->and($assignment->assigned_by_user_id)->toBe($lead);
    Event::assertDispatched(AssignmentAccepted::class);
    Event::assertDispatched(RosterActionRecorded::class, fn (RosterActionRecorded $e): bool => $e->action === 'staffing.assigned' && $e->actorUserId === $lead);
});

it('refuses a second slot on the same shift for one person', function (): void {
    $this->withBrand();
    $role = staffingTestRole(headcount: 1);
    $second = ShiftRole::factory()->forShift($role->shift()->withoutGlobalScopes()->firstOrFail())->create();
    $userId = (string) Str::ulid();
    app(ClaimShiftRole::class)->handle($role, $userId);

    expect(fn () => app(ClaimShiftRole::class)->handle($second, $userId))->toThrow(ShiftRoleUnavailableException::class);
});

it('declines an offer without a domain event and audits it', function (): void {
    Event::fake([AssignmentReleased::class, RosterActionRecorded::class]);
    $this->withBrand();
    $offer = app(ClaimShiftRole::class)->handle(staffingTestRole(requiresApproval: true), (string) Str::ulid());

    $declined = app(DeclineAssignment::class)->handle($offer, (string) Str::ulid());

    expect($declined->state)->toBe(AssignmentState::Declined);
    Event::assertNotDispatched(AssignmentReleased::class);
    Event::assertDispatched(RosterActionRecorded::class, fn (RosterActionRecorded $e): bool => $e->action === 'staffing.declined');
});

it('dispatches acceptance only after the transaction commits', function (): void {
    Event::fake([AssignmentAccepted::class]);
    $this->withBrand();
    $role = staffingTestRole();

    try {
        DB::transaction(function () use ($role): void {
            app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(AssignmentAccepted::class);
});

it('claim after a time change lands on the shift as it is now', function (): void {
    $this->withBrand();
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    app(UpdateShift::class)->handle($shift->refresh(), staffingInput($team->id, '2026-11-21T10:00:00', '2026-11-21T12:00:00'), 1);

    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), (string) Str::ulid());

    expect($assignment->shift()->withoutGlobalScopes()->firstOrFail()->starts_at->setTimezone('Europe/Berlin')->format('Y-m-d H:i'))->toBe('2026-11-21 10:00');
});

it('refuses a claim on a cancelled shift', function (): void {
    $this->withBrand();
    $role = staffingTestRole();
    app(CancelShift::class)->handle($role->shift()->withoutGlobalScopes()->firstOrFail(), actorUserId: null);

    expect(fn () => app(ClaimShiftRole::class)->handle($role, (string) Str::ulid()))
        ->toThrow(ShiftRoleUnavailableException::class, 'cancelled');
});

it('does not raise an understaffed alert for a release caused by cancelling the shift', function (): void {
    Event::fake([ShiftUnderstaffed::class, AssignmentReleased::class, RosterActionRecorded::class]);
    $this->withBrand();
    $role = staffingTestRole();
    $assignment = app(ClaimShiftRole::class)->handle($role, (string) Str::ulid());
    $lead = (string) Str::ulid();

    app(ReleaseAssignment::class)->handle($assignment, CancelShift::REASON, $lead);

    Event::assertDispatched(AssignmentReleased::class);
    Event::assertNotDispatched(ShiftUnderstaffed::class);
    Event::assertDispatched(RosterActionRecorded::class, fn (RosterActionRecorded $e): bool => $e->action === 'staffing.released'
        && $e->actorUserId === $lead && $e->context['reason'] === CancelShift::REASON);
});

it('releases once when two callers hold their own copy of the assignment', function (): void {
    Event::fake([AssignmentReleased::class, RosterActionRecorded::class]);
    $this->withBrand();
    $assignment = app(ClaimShiftRole::class)->handle(staffingTestRole(), (string) Str::ulid());
    $first = Assignment::withoutBrandScope()->findOrFail($assignment->id);
    $second = Assignment::withoutBrandScope()->findOrFail($assignment->id);

    app(ReleaseAssignment::class)->handle($first, 'released', (string) Str::ulid());
    $again = app(ReleaseAssignment::class)->handle($second, 'released', (string) Str::ulid());

    expect($again->state)->toBe(AssignmentState::Released);
    Event::assertDispatchedTimes(AssignmentReleased::class, 1);
    expect(Event::dispatched(RosterActionRecorded::class, fn (RosterActionRecorded $e): bool => $e->action === 'staffing.released'))->toHaveCount(1);
});

// A pre-check in the controller runs outside the lock; when a concurrent
// change wins, the Action answers with a typed refusal rather than a bare
// RuntimeException the console could only show as a 500.
it('refuses with a typed reason when an offer is no longer open or the shift is cancelled', function (): void {
    $this->withBrand();
    $gated = staffingTestRole(requiresApproval: true, headcount: 2);
    $offer = app(ClaimShiftRole::class)->handle($gated, (string) Str::ulid());
    app(DeclineAssignment::class)->handle($offer, (string) Str::ulid());
    $accepted = app(ClaimShiftRole::class)->handle(staffingTestRole(), (string) Str::ulid());

    expect(fn () => app(ConfirmAssignment::class)->handle($offer))
        ->toThrow(fn (StaffingRefused $refusal) => expect($refusal->reason)->toBe(StaffingRefused::REASON_NOT_OPEN))
        ->and(fn () => app(DeclineAssignment::class)->handle($accepted, (string) Str::ulid()))
        ->toThrow(fn (StaffingRefused $refusal) => expect($refusal->reason)->toBe(StaffingRefused::REASON_NOT_OPEN));

    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(CreateShift::class)->handle($summary, $team, staffingInput($team->id));
    $cancelled = app(CancelShift::class)->handle($shift, actorUserId: null);

    expect(fn () => app(PublishShift::class)->handle($shift))
        ->toThrow(fn (StaffingRefused $refusal) => expect($refusal->reason)->toBe(StaffingRefused::REASON_CANCELLED))
        ->and(fn () => app(UpdateShift::class)->handle($shift, staffingInput($team->id, roles: []), $cancelled->version))
        ->toThrow(fn (StaffingRefused $refusal) => expect($refusal->reason)->toBe(StaffingRefused::REASON_CANCELLED));
});
