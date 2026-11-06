<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Concerns\GuardsRoleWrites;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\RoleActionRecorded;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A new role on a team (a brand, or the operator) with its capability grants
 * (ADR-0013: capabilities are enums, roles are data); `SaveRole::create()`
 * until step 5 (R58). Grants are validated against the discovered catalogue:
 * a name no module declares cannot be granted, and granting a declared one
 * upserts its row exactly as `permissions:sync` would.
 */
final class CreateRole implements AuthorizesRows, AuthorizingAction
{
    use GuardsRoleWrites;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRoles;
    }

    /** Step 5 (R50): the team is a brand of the scope, or the operator team for an operator user. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $teamId = $arguments[0] ?? null;

        return is_string($teamId) && $this->mayActOnTeam($actor, $teamId);
    }

    /** @param  list<string>  $permissions */
    public function handle(string $teamId, string $name, array $permissions): Role
    {
        return DB::transaction(function () use ($teamId, $name, $permissions): Role {
            $this->guardName($teamId, $name, null);
            $granted = $this->guardPermissions($permissions, $teamId);

            $role = Role::query()->create([
                'name' => $name,
                'guard_name' => 'web',
                'brand_id' => $teamId,
            ]);

            $role->syncPermissions($granted);

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            AfterCommit::dispatch(new RoleActionRecorded('platform.role-created', (string) $role->getKey(), $teamId, ['name' => $name, 'permissions' => implode(',', $permissions)]));

            return $role;
        });
    }
}
