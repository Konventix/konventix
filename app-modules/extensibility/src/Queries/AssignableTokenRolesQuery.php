<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Role;

/**
 * The roles a token may be given by the asking actor (argument `[0]`: the
 * operator ULID): the operator's own roles that the actor holds itself —
 * nobody mints a token stronger than they are (`GrantsOnlyHeldRoles`). A
 * system actor holds nothing but may grant any operator role, as the Actions
 * let it. The held-role lookup is a subselect on `model_has_roles` in the
 * operator's team.
 *
 * @implements Query<Role>
 */
final class AssignableTokenRolesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageApiTokens;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = (string) ($arguments[0] ?? '');
        $roles = Role::query()->where('brand_id', $operatorId);

        if ($actor->type === ActorType::System) {
            return $roles;
        }

        return $roles->whereIn('id', DB::table('model_has_roles')
            ->select('role_id')
            ->where('model_type', $actor->principal?->getMorphClass())
            ->where('model_id', $actor->id)
            ->where('brand_id', $operatorId));
    }
}
