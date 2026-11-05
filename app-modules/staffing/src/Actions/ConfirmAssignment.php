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
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;

/**
 * A lead confirms an offered assignment on an approval-gated team
 * (D-STF-01).
 *
 * Emits `AssignmentAccepted` — the very same event a direct self-service
 * claim emits — so Admission's crew-badge listener has exactly one thing to
 * react to, regardless of which route the person took to get rostered.
 *
 * The shift row is locked first so a confirmation serialises with
 * `CancelShift`; a cancelled shift confirms nobody. The event and the
 * `staffing.confirmed` audit entry follow the commit.
 */
final class ConfirmAssignment implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Assignment $assignment, ?string $actorUserId = null): Assignment
    {
        return DB::transaction(function () use ($assignment, $actorUserId): Assignment {
            $shift = Shift::withoutBrandScope()->whereKey($assignment->shift_id)->lockForUpdate()->firstOrFail();

            if ($shift->isCancelled()) {
                throw ShiftRoleUnavailableException::cancelled($shift->id);
            }

            $locked = Assignment::withoutBrandScope()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if ($locked->state === AssignmentState::Accepted) {
                return $locked;
            }

            if ($locked->state !== AssignmentState::Offered) {
                throw StaffingRefused::notOpen($locked->id, $locked->state->value, 'confirmed');
            }

            $locked->forceFill([
                'state' => AssignmentState::Accepted,
                'responded_at' => now(),
            ])->save();

            $role = $locked->shiftRole()->withoutGlobalScopes()->firstOrFail();

            $this->announce(new AssignmentAccepted(
                assignmentId: $locked->id,
                shiftId: $shift->id,
                shiftRoleId: $role->id,
                eventId: $shift->event_id,
                brandId: $locked->brand_id,
                userId: $locked->user_id,
                role: $role->admission_role,
                startsAt: $shift->starts_at->toIso8601String(),
                endsAt: $shift->ends_at->toIso8601String(),
                acceptedAt: now()->toIso8601String(),
            ));

            $this->announce(new RosterActionRecorded(
                action: 'staffing.confirmed',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: $actorUserId,
                context: ['shift_id' => $shift->id, 'shift_role_id' => $role->id, 'user_id' => $locked->user_id],
            ));

            return $locked;
        });
    }
}
