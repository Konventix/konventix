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
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * Deletes an empty team. A team with shifts — drafts included — is refused:
 * the lead moves or deletes them first. Its cells in the crew matrix go with
 * it and nothing else (#661). The `staffing.team-deleted` audit
 * entry follows the commit.
 */
final class DeleteTeam implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageTeams;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Team $team): void
    {
        DB::transaction(function () use ($team): void {
            // The team row is locked so a `CreateShift` (which takes it shared)
            // cannot slip a shift in between the check and the delete.
            $locked = Team::withoutBrandScope()
                ->where('brand_id', $team->brand_id)
                ->whereKey($team->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            $hasShifts = Shift::withoutBrandScope()
                ->where('brand_id', $team->brand_id)
                ->where('team_id', $team->id)
                ->exists();

            if ($hasShifts) {
                throw TeamHasShifts::for($team->id);
            }

            // The crew matrix cells of the team go with it (the foreign key
            // cascades); the people stay on the crew list and keep their
            // tickets (#661). The count is for the audit entry.
            $cells = CrewTeamMembership::withoutBrandScope()->where('team_id', $locked->id)->count();

            $locked->delete();

            $this->forgetCrewSection($locked->brand_id, $locked->event_id);

            $this->announce(new RosterActionRecorded(
                action: 'staffing.team-deleted',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: null,
                context: ['event_id' => $locked->event_id, 'name' => $locked->name, 'crew_cells' => $cells],
            ));
        });
    }
}
