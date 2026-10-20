<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Permissions\RoleConsoleReader;

/**
 * Roles of the teams in reach (step-5 R50, Task 10 ruling 2): the console
 * scope's brands, plus the operator team for an operator user. `[0]` narrows
 * to one team. The finder of the role editor and of assign/revoke: a role out
 * of reach answers 404. A non-system actor with an unresolved scope reaches
 * no team (fails closed).
 *
 * @implements Query<Role>
 */
final class RolesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageRoles;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $teamId = $arguments[0] ?? null;
        $teamKey = (string) config('permission.column_names.team_foreign_key');
        $scope = app(ConsoleScope::class);
        $teams = $actor->type === ActorType::System
            ? null
            : ($scope->isResolved() ? app(RoleConsoleReader::class)->reachableTeamIds($scope) : []);

        return Role::query()
            ->when($teams !== null, fn (Builder $query) => $query->whereIn($teamKey, $teams))
            ->when(is_string($teamId), fn (Builder $query) => $query->where($teamKey, $teamId));
    }
}
