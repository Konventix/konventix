<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions\Concerns;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;

/**
 * The one placement body behind `ClaimShiftRole` (self-service) and
 * `AssignShiftRole` (a lead places someone).
 *
 * Locks are taken shift first, then role — the order `CancelShift` and
 * `UpdateShift` use — so a placement serialises with a cancellation and with
 * another placement on the same shift, which is what makes the
 * one-slot-per-shift check race-free. The per-role double sign-up is still
 * caught by the partial unique index, because a double-tap is exactly the
 * race a read-then-write loses.
 */
trait PlacesAssignment
{
    use AnnouncesAfterCommit;

    /**
     * @param  bool  $direct  a lead places the person (accepted outright), not a self-service claim
     * @param  string|null  $assignedByUserId  the lead placing the person; null for a self-service claim, and for a
     *                                         token (an API token is no user: the audit entry names it from the ambient actor)
     */
    private function place(ShiftRole $shiftRole, string $userId, bool $direct, ?string $assignedByUserId): Assignment
    {
        return DB::transaction(function () use ($shiftRole, $userId, $direct, $assignedByUserId): Assignment {
            $shift = Shift::withoutBrandScope()->whereKey($shiftRole->shift_id)->lockForUpdate()->firstOrFail();

            if ($shift->isCancelled()) {
                throw ShiftRoleUnavailableException::cancelled($shift->id);
            }

            if (! $shift->isPublished()) {
                throw ShiftRoleUnavailableException::notPublished($shift->id);
            }

            // Locked so two concurrent claims cannot both read the same
            // remaining headcount and both pass.
            $locked = ShiftRole::withoutBrandScope()
                ->whereKey($shiftRole->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isFull()) {
                throw ShiftRoleUnavailableException::full($locked->id, $locked->required_headcount);
            }

            $alreadyOnShift = Assignment::withoutBrandScope()
                ->where('brand_id', $shift->brand_id)
                ->where('shift_id', $shift->id)
                ->where('user_id', $userId)
                ->whereIn('state', [AssignmentState::Offered->value, AssignmentState::Accepted->value, AssignmentState::Completed->value])
                ->exists();

            if ($alreadyOnShift) {
                throw ShiftRoleUnavailableException::alreadyOnShift($shift->id, $userId);
            }

            $approvalNeeded = ! $direct && $shift->team()->withoutGlobalScopes()->firstOrFail()->requires_approval;

            $assignment = new Assignment([
                'shift_id' => $shift->id,
                'shift_role_id' => $locked->id,
                'user_id' => $userId,
                'assigned_by_user_id' => $assignedByUserId,
                'state' => $approvalNeeded ? AssignmentState::Offered : AssignmentState::Accepted,
                'offered_at' => $approvalNeeded ? now() : null,
                'responded_at' => $approvalNeeded ? null : now(),
            ]);
            // brand_id from the shift role, not ambient context (ADR-0010).
            $assignment->forceFill(['brand_id' => $locked->brand_id]);

            try {
                $assignment->save();
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'assignments_one_live_per_person')) {
                    throw ShiftRoleUnavailableException::alreadySignedUp($locked->id, $userId);
                }

                throw $e;
            }

            if (! $approvalNeeded) {
                $this->announce(self::acceptance($assignment, $locked, $shift));

                // An accepted placement makes the person crew of the event and
                // puts them in the team of the shift (#661, D-CRW-02).
                (new CrewMembership)->reconcile($assignment->brand_id, $shift->event_id, $userId);
            }

            $this->announce(new RosterActionRecorded(
                action: $direct ? 'staffing.assigned' : ($approvalNeeded ? 'staffing.requested' : 'staffing.claimed'),
                subjectId: $assignment->id,
                brandId: $assignment->brand_id,
                actorUserId: $direct ? $assignedByUserId : $userId,
                context: ['shift_id' => $shift->id, 'shift_role_id' => $locked->id, 'user_id' => $userId],
            ));

            return $assignment;
        });
    }

    /**
     * Still announced for what listens to roster changes (the public crew
     * section's cache). Admission no longer reacts to it: since #661 it
     * listens to `CrewMemberAdded`, which {@see CrewMembership} sends.
     */
    private static function acceptance(Assignment $assignment, ShiftRole $role, Shift $shift): AssignmentAccepted
    {
        return new AssignmentAccepted(
            assignmentId: $assignment->id,
            shiftId: $shift->id,
            shiftRoleId: $role->id,
            eventId: $shift->event_id,
            brandId: $assignment->brand_id,
            userId: $assignment->user_id,
            role: $role->admission_role,
            startsAt: $shift->starts_at->toIso8601String(),
            endsAt: $shift->ends_at->toIso8601String(),
            acceptedAt: now()->toIso8601String(),
        );
    }
}
