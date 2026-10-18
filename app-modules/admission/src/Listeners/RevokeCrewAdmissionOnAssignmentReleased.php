<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\RevokeCrewAdmission;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Staffing\Events\AssignmentReleased;

/**
 * The reverse of {@see IssueCrewAdmissionOnAssignmentAccepted} (#130, #134):
 * a released assignment — by the staffer, a lead, or a cancelled shift —
 * takes its crew badge with it.
 *
 * `Konventix\Staffing\Events\AssignmentReleased` is the only Staffing import,
 * inside the sanctioned `Events\` sub-namespace (ADR-0004). Everything past
 * this line sees scalars.
 */
final class RevokeCrewAdmissionOnAssignmentReleased
{
    /**
     * Dispatched as `admission:crew-revoke` (ADR-0015 step 2, §3.4); the
     * dispatcher is resolved here (`.ai/rules/listeners.md`).
     */
    public function handle(AssignmentReleased $event): void
    {
        app(ActionDispatcher::class)
            ->as(Actor::system('admission:crew-revoke'))
            ->dispatch(RevokeCrewAdmission::class, $event->assignmentId, $event->brandId);
    }
}
