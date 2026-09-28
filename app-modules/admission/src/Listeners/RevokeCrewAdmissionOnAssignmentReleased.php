<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\RevokeCrewAdmission;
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
    public function __construct(
        private readonly RevokeCrewAdmission $action,
    ) {}

    public function handle(AssignmentReleased $event): void
    {
        $this->action->handle($event->assignmentId, $event->brandId);
    }
}
