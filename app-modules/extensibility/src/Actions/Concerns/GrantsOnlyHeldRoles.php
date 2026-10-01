<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

trait GrantsOnlyHeldRoles
{
    /**
     * Every role must be an operator-scope role (brand_id = operator) the
     * actor holds itself — nobody mints a token stronger than they are.
     *
     * @param  list<string>  $roleIds
     */
    private function onlyHeldRoles(Actor $actor, string $operatorId, array $roleIds): bool
    {
        if ($roleIds === []) {
            return true;
        }

        $operatorRoles = Role::query()->where('brand_id', $operatorId)->whereKey($roleIds)->count();

        if ($operatorRoles !== count(array_unique($roleIds))) {
            return false;
        }

        if ($actor->type === ActorType::System) {
            return true;
        }

        $held = DB::table('model_has_roles')
            ->where('model_type', $actor->principal?->getMorphClass())
            ->where('model_id', $actor->id)
            ->where('brand_id', $operatorId)
            ->pluck('role_id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        return array_diff($roleIds, $held) === [];
    }

    /**
     * Run a callback with the spatie team set to the operator, restoring the
     * previous team afterwards, so a command writes the operator team too.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inOperatorTeam(string $operatorId, callable $callback): mixed
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($operatorId);

        try {
            return $callback();
        } finally {
            $registrar->setPermissionsTeamId($previous);
        }
    }
}
