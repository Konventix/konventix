<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Actions\Concerns\PlacesAssignment;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferMembership;

/**
 * A lead places a person on a shift role from the console (#130).
 *
 * The placement is accepted outright even on an approval team: the approval
 * gate exists so a lead vets self-service claims, and here the lead is the
 * one placing. `assigned_by_user_id` records who did it. Every other guard —
 * published, not cancelled, headcount, one slot per shift, no double
 * sign-up — is the self-service claim's (`PlacesAssignment`).
 *
 * Only members of the role's brand are assignable (addendum §5): the picker
 * offers no one else, and a hand-crafted id must not put a stranger on the
 * crew. The rule lives here, not in a controller, so no other caller can
 * bypass it.
 *
 * `$actorUserId` is the lead who placed the person; null when the caller is
 * not a user (an API token), whose audit entry then names the ambient actor.
 */
final class AssignShiftRole implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use PlacesAssignment;

    public static function capability(): BackedEnum
    {
        return Permission::ManageAssignments;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws NotABrandMember
     */
    public function handle(ShiftRole $role, string $userId, ?string $actorUserId = null): Assignment
    {
        $isMember = StafferMembership::withoutBrandScope()
            ->where('brand_id', $role->brand_id)
            ->where('user_id', $userId)
            ->exists();

        if (! $isMember) {
            throw NotABrandMember::for($userId, $role->brand_id);
        }

        return $this->place($role, $userId, direct: true, assignedByUserId: $actorUserId);
    }
}
