<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftUnderstaffed;
use Konventix\Staffing\Models\Assignment;

/**
 * Gives a shift back — by the staffer or by a lead.
 *
 * Emits `ShiftUnderstaffed` only when the release actually opens a gap. A
 * shift published short was already short; re-announcing that on every
 * unrelated change is how an alert becomes noise. The useful moment to tell a
 * lead is when the roster changed under them. A release caused by cancelling
 * the shift (`CancelShift::REASON`) opens no gap worth telling anyone about:
 * the shift itself is gone.
 *
 * Declining an offer and releasing an accepted shift end in different states
 * on purpose: only the second leaves a hole in a roster people were counting
 * on.
 *
 * Idempotent — releasing twice (a click plus a queued job) emits once, also
 * when each caller holds its own copy of the row: the row is re-read under
 * `lockForUpdate()` inside the transaction, as `ConfirmAssignment` does. All
 * events, and the `staffing.released` audit entry (actor: the holder for a
 * give-back, the lead otherwise, null for the system), follow the commit.
 */
final class ReleaseAssignment implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    /**
     * A lead's release. The holder gives their own shift back through
     * `GiveBackShift`, which calls this Action's `handle()`; `CancelShift`
     * calls it for every live assignment of a cancelled shift.
     */
    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Assignment $assignment, string $reason = 'released', ?string $actorUserId = null): Assignment
    {
        return DB::transaction(function () use ($assignment, $reason, $actorUserId): Assignment {
            // Re-read under a row lock and act on that row: two callers
            // holding their own copy must not both see a live slot.
            $assignment = Assignment::withoutBrandScope()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if (! $assignment->state->occupiesSlot()) {
                return $assignment;
            }

            $wasAccepted = $assignment->state === AssignmentState::Accepted;
            $wasCrew = in_array($assignment->state, CrewMembership::ACTIVE, true);

            $assignment->forceFill([
                'state' => $wasAccepted ? AssignmentState::Released : AssignmentState::Declined,
                'responded_at' => now(),
            ])->save();

            $shift = $assignment->shift()->withoutGlobalScopes()->firstOrFail();

            // The person stays crew while another assignment or the list holds
            // them; otherwise the list row goes and Admission takes the ticket
            // back (#661, D-CRW-02). An offer that was never accepted changes
            // nothing about the crew.
            if ($wasCrew) {
                (new CrewMembership)->reconcile($assignment->brand_id, $shift->event_id, $assignment->user_id);
            }

            $this->announce(new AssignmentReleased(
                assignmentId: $assignment->id,
                shiftId: $shift->id,
                eventId: $shift->event_id,
                brandId: $assignment->brand_id,
                userId: $assignment->user_id,
                reason: $reason,
                releasedAt: now()->toIso8601String(),
            ));

            $role = $assignment->shiftRole()->withoutGlobalScopes()->firstOrFail();
            $filled = $role->filledHeadcount();

            if ($reason !== CancelShift::REASON && $filled < $role->required_headcount) {
                $this->announce(new ShiftUnderstaffed(
                    shiftId: $shift->id,
                    shiftRoleId: $role->id,
                    eventId: $shift->event_id,
                    brandId: $assignment->brand_id,
                    requiredHeadcount: $role->required_headcount,
                    acceptedHeadcount: $filled,
                    detectedAt: now()->toIso8601String(),
                ));
            }

            $this->announce(new RosterActionRecorded(
                action: 'staffing.released',
                subjectId: $assignment->id,
                brandId: $assignment->brand_id,
                actorUserId: $actorUserId,
                context: ['shift_id' => $shift->id, 'shift_role_id' => $role->id, 'user_id' => $assignment->user_id, 'reason' => $reason],
            ));

            return $assignment->refresh();
        });
    }
}
