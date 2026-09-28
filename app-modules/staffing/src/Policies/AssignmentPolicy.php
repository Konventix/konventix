<?php

declare(strict_types=1);

namespace Konventix\Staffing\Policies;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Assignment;

/**
 * Who may act on one assignment as its holder (D-STF-01).
 *
 * Managing *other people's* assignments is a lead's capability and is
 * checked with `Gate::authorize(ManageAssignments)` where it is used; this
 * policy answers the self-service half — giving back your own shift — which
 * depends on the row, not only on the capability.
 *
 * The user is typed as the contract: Staffing may not import Identity's
 * `User` (ADR-0004).
 */
final class AssignmentPolicy
{
    /**
     * The holder of the assignment, holding the self-service capability.
     */
    public function giveBack(Authenticatable $user, Assignment $assignment): bool
    {
        return $user->getAuthIdentifier() === $assignment->user_id
            && $user instanceof Authorizable
            && $user->can(Permission::ClaimOwnShifts->value);
    }
}
