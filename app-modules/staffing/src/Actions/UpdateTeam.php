<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Team;

/**
 * Renames a team, re-tags its area, or switches its approval mode. Switching
 * `requires_approval` affects only future claims: existing assignments keep
 * the state they were given.
 *
 * Own transaction, like `CreateTeam`: a name clash rolls back to a savepoint.
 */
final class UpdateTeam implements AuthorizesRows, AuthorizingAction
{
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
        return DB::transaction(function () use ($team, $name, $area, $requiresApproval): Team {
            $team->fill([
                'name' => $name,
                'area' => $area,
                'requires_approval' => $requiresApproval,
            ])->save();

            return $team;
        });
    }
}
