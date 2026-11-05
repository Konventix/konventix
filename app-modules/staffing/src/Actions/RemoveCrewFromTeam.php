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
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\CrewTeamHeldByShifts;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * Empties a cell of the crew matrix: the person is no longer in that team
 * (#661). They stay on the crew list and keep their ticket.
 *
 * Refused while they hold an active shift of the team (`CrewTeamHeldByShifts`):
 * the shift puts them in the team, so the cell would come back with the next
 * change of their roster. Idempotent: an empty cell stays empty.
 *
 * @throws CrewTeamHeldByShifts
 */
final class RemoveCrewFromTeam implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(CrewMember $member, Team $team, ?string $actorUserId = null): void
    {
        DB::transaction(function () use ($member, $team, $actorUserId): void {
            $heldByShift = Assignment::withoutBrandScope()
                ->where('brand_id', $member->brand_id)
                ->where('user_id', $member->user_id)
                ->whereIn('state', array_map(static fn (AssignmentState $state): string => $state->value, CrewMembership::ACTIVE))
                ->whereIn('shift_id', Shift::withoutBrandScope()->where('brand_id', $member->brand_id)->where('team_id', $team->id)->select('id'))
                ->exists();

            if ($heldByShift) {
                throw CrewTeamHeldByShifts::for($member->user_id, $team->id);
            }

            $removed = CrewTeamMembership::withoutBrandScope()
                ->where('crew_member_id', $member->id)
                ->where('team_id', $team->id)
                ->delete();

            if ($removed === 0) {
                return;
            }

            $this->forgetCrewSection($member->brand_id, $member->event_id);

            $this->announce(new RosterActionRecorded(
                action: 'staffing.crew-team-removed',
                subjectId: $member->id,
                brandId: $member->brand_id,
                actorUserId: $actorUserId,
                context: ['event_id' => $member->event_id, 'user_id' => $member->user_id, 'team_id' => $team->id],
            ));
        });
    }
}
