<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Platform\Audience\CrewRoster;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Staffing\Events\CrewMemberAdded;

/**
 * D-STF-01's contract, from Admission's side, since #661: "a person who is
 * crew gets the crew ticket via event contract (Staffing emits, Admission
 * listens)". Staffing decides who is crew, by the crew list or by a shift, and
 * says so; this module only reacts and never reads Staffing's tables.
 *
 * `Konventix\Staffing\Events\CrewMemberAdded` is a sanctioned cross-module
 * import, as `AssignmentAccepted` was: the `Events\` sub-namespace is the one
 * exemption (ADR-0004). Everything past this line sees scalars.
 *
 * The event is handled after its commit, so it can arrive after a later
 * `CrewMemberRemoved` for the same person. It says what happened, not what is
 * true: the ticket follows Platform's `CrewRoster` (answered by Staffing), and
 * a person who is no longer crew gets none.
 */
final class IssueCrewAdmissionOnCrewMemberAdded
{
    /**
     * Dispatched as `admission:crew-issue` (ADR-0015 step 2, §3.4); the
     * dispatcher is resolved here, not injected (`.ai/rules/listeners.md`).
     */
    public function handle(CrewMemberAdded $event): void
    {
        if (! app(CrewRoster::class)->isCrew($event->brandId, $event->eventId, $event->userId)) {
            return;
        }

        app(ActionDispatcher::class)->as(Actor::system('admission:crew-issue'))->dispatch(
            IssueCrewAdmission::class,
            eventId: $event->eventId,
            brandId: $event->brandId,
            userId: $event->userId,
        );
    }
}
