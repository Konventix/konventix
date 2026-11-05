<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Exceptions\TeamNameTaken;
use Konventix\Staffing\Models\Team;

/**
 * Renames a team, re-tags its area, or switches its approval mode. Switching
 * `requires_approval` affects only future claims: existing assignments keep
 * the state they were given.
 *
 * Own transaction, like `CreateTeam`: a name clash rolls back to a savepoint
 * and surfaces as `TeamNameTaken`. The `staffing.team-updated` audit entry
 * follows the commit.
 *
 * @throws TeamNameTaken
 */
final class UpdateTeam implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Team $team, string $name, ?string $area, bool $requiresApproval): Team
    {
        try {
            return DB::transaction(function () use ($team, $name, $area, $requiresApproval): Team {
                $team->fill([
                    'name' => $name,
                    'area' => $area,
                    'requires_approval' => $requiresApproval,
                ])->save();

                $this->announce(new RosterActionRecorded(
                    action: 'staffing.team-updated',
                    subjectId: $team->id,
                    brandId: $team->brand_id,
                    actorUserId: null,
                    context: ['event_id' => $team->event_id, 'name' => $name],
                ));

                return $team;
            });
        } catch (QueryException $e) {
            throw str_contains($e->getMessage(), TeamNameTaken::CONSTRAINT) ? TeamNameTaken::onEvent($team->event_id, $name) : $e;
        }
    }
}
