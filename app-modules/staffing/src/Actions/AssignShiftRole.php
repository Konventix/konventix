<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Konventix\Staffing\Actions\Concerns\PlacesAssignment;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\ShiftRole;

/**
 * A lead places a person on a shift role from the console (#130).
 *
 * The placement is accepted outright even on an approval team: the approval
 * gate exists so a lead vets self-service claims, and here the lead is the
 * one placing. `assigned_by_user_id` records who did it. Every other guard —
 * published, not cancelled, headcount, one slot per shift, no double
 * sign-up — is the self-service claim's (`PlacesAssignment`).
 */
final class AssignShiftRole
{
    use PlacesAssignment;

    public function handle(ShiftRole $role, string $userId, string $actorUserId): Assignment
    {
        return $this->place($role, $userId, assignedByUserId: $actorUserId);
    }
}
