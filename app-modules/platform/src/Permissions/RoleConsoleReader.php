<?php

declare(strict_types=1);

namespace Konventix\Platform\Permissions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The role console's side reads (step-5 R12): the teams a person may
 * administer and a proven role's members, off the pivot, people only
 * (`model_type` = the user model; API tokens hold roles too, ADR-0073).
 */
final class RoleConsoleReader
{
    /** @return list<string> */
    public function reachableTeamIds(ConsoleScope $scope): array
    {
        return array_values(array_filter([
            ...$scope->brandIds(),
            $scope->isOperatorUser() ? (string) $scope->operatorId() : null,
        ]));
    }

    /** @return list<string> */
    public function memberIds(Role $role): array
    {
        $teamKey = (string) config('permission.column_names.team_foreign_key');

        return array_values(DB::table(config('permission.table_names.model_has_roles'))
            ->where('role_id', $role->getKey())
            ->where($teamKey, $role->getAttribute($teamKey))
            ->where('model_type', (string) config('auth.providers.users.model'))
            ->pluck('model_id')
            ->map(strval(...))
            ->all());
    }
}
