<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\RevokeCrewAdmission;
use Konventix\Platform\Audience\CrewRoster;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Staffing\Events\CrewMemberRemoved;

/**
 * The reverse of {@see IssueCrewAdmissionOnCrewMemberAdded} (#130, #661): a
 * person who is no longer crew — removed from the list, or their last shift
 * ended — takes their crew ticket with them, checked in or not.
 *
 * `Konventix\Staffing\Events\CrewMemberRemoved` is the only Staffing import,
 * inside the sanctioned `Events\` sub-namespace (ADR-0004). Everything past
 * this line sees scalars.
 *
 * Like its counterpart it follows the truth, not the order events arrive in:
 * a person who is crew again by the time this runs keeps their ticket (the
 * `CrewMemberAdded` of the second commit makes sure they have one).
 */
final class RevokeCrewAdmissionOnCrewMemberRemoved
{
    /**
     * Dispatched as `admission:crew-revoke` (ADR-0015 step 2, §3.4); the
     * dispatcher is resolved here (`.ai/rules/listeners.md`).
     */
    public function handle(CrewMemberRemoved $event): void
    {
        if (app(CrewRoster::class)->isCrew($event->brandId, $event->eventId, $event->userId)) {
            return;
        }

        app(ActionDispatcher::class)
            ->as(Actor::system('admission:crew-revoke'))
            ->dispatch(RevokeCrewAdmission::class, $event->eventId, $event->brandId, $event->userId);
    }
}
