<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Actions\Concerns\PlacesAssignment;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\ShiftRole;

/**
 * Self-service sign-up for a shift role (D-STF-01).
 *
 * **A claim on an open team is accepted outright, not offered.** D-STF-01
 * settles self-service *with* per-team approval as the opt-in, so making
 * every volunteer wait for a rubber stamp would invert the decision. A team
 * that sets `requires_approval` gets `offered` instead, and a lead confirms.
 *
 * Either way the slot is occupied immediately: an outstanding offer is a slot
 * a lead must not fill twice while waiting for an answer, which is why
 * `AssignmentState::occupiesSlot()` counts both.
 *
 * Double sign-up is prevented by a partial unique index rather than a check,
 * because a double-tap on a phone at a venue is exactly the race a
 * read-then-write loses — and a coverage count that silently overstates who
 * is coming is worse than a rejected tap.
 *
 * One person holds at most one slot per shift, and a cancelled shift takes
 * nobody. The body is shared with `AssignShiftRole` (`PlacesAssignment`);
 * events and the `staffing.claimed` / `staffing.requested` audit entry
 * follow the commit, with the holder as the actor.
 */
final class ClaimShiftRole implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use PlacesAssignment;

    public static function capability(): BackedEnum
    {
        return Permission::ClaimOwnShifts;
    }

    /**
     * Only for oneself: the user being placed (`handle()`'s second argument)
     * must be the actor. The system actor (the demo seeder) may place anyone.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $userId = $arguments[1] ?? $arguments['userId'] ?? null;

        if ($actor->type !== ActorType::System && ($actor->type !== ActorType::User || $actor->id !== $userId)) {
            return false;
        }

        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(ShiftRole $shiftRole, string $userId): Assignment
    {
        return $this->place($shiftRole, $userId, direct: false, assignedByUserId: null);
    }
}
