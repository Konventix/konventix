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
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\StafferMembership;

/**
 * A lead puts a person on the crew list of an event, with no team and no shift
 * (#661, D-CRW-02): the way a small event gets its crew. The person has an
 * entry ticket for the whole event as soon as the commit lands (Admission
 * reacts to `CrewMemberAdded`), and nobody is told: no mail, as for crew that
 * comes in through a shift (D-CRW-05).
 *
 * Only members of the event's brand can be added, as for a placement on a shift
 * (`AssignShiftRole`): the picker offers no one else and a hand-crafted id must
 * not put a stranger on the crew. Someone already on the list through a shift
 * becomes a manual member, so their shifts ending no longer takes them off;
 * adding twice changes nothing.
 *
 * `$actorUserId` is the lead; null when the caller is an API token, whose audit
 * entry then names the ambient actor.
 *
 * @throws NotABrandMember
 */
final class AddCrewMember implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(EventSummary $event, string $userId, ?string $actorUserId = null): CrewMember
    {
        $isMember = StafferMembership::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('user_id', $userId)
            ->exists();

        if (! $isMember) {
            throw NotABrandMember::for($userId, $event->brand_id);
        }

        return DB::transaction(function () use ($event, $userId, $actorUserId): CrewMember {
            [$member, $created] = (new CrewMembership)->addManually($event->brand_id, $event->event_id, $userId, $actorUserId);

            $this->announce(new RosterActionRecorded(
                action: 'staffing.crew-added',
                subjectId: $member->id,
                brandId: $member->brand_id,
                actorUserId: $actorUserId,
                context: ['event_id' => $event->event_id, 'user_id' => $userId, 'new' => $created],
            ));

            return $member;
        });
    }
}
