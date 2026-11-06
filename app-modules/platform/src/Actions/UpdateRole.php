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
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\RoleActionRecorded;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Renames and re-grants a role under the same guards as `CreateRole`;
 * `SaveRole::update()` until step 5 (R58).
 */
final class UpdateRole implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use GuardsRoleWrites;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRoles;
    }

    /** Step 5 (R50): the role's team is in reach. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $role = $arguments[0] ?? null;

        return $role instanceof Role && $this->mayActOnTeam($actor, (string) $role->getAttribute('brand_id'));
    }

    /** @param  list<string>  $permissions */
    public function handle(Role $role, string $name, array $permissions): Role
    {
        return DB::transaction(function () use ($role, $name, $permissions): Role {
            $this->guardName((string) $role->getAttribute('brand_id'), $name, $role->getKey());
            $before = array_values(array_map('strval', $role->permissions()->pluck('name')->all()));
            $this->guardPermissions($permissions, (string) $role->getAttribute('brand_id'), $before);

            // Dry run (#741): every guard ran, nothing is written and the cache is left alone.
            if (app(DryRunContext::class)->active()) {
                return $this->simulatedRole($role->forceFill(['name' => $name, 'customized_at' => now()]), $permissions);
            }

            $granted = $this->permissionRows($permissions);

            // The operator touched it: from now on `permissions:sync` leaves
            // this row alone (ADR-0045). Stamped on every edit, not only on a
            // change — intent is recorded, never inferred from the grants.
            $role->forceFill(['name' => $name, 'customized_at' => now()])->save();
            $role->syncPermissions($granted);

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            AfterCommit::dispatch(new RoleActionRecorded('platform.role-updated', (string) $role->getKey(), (string) $role->getAttribute('brand_id'), [
                'name' => $name,
                'added' => implode(',', array_values(array_diff($permissions, $before))),
                'removed' => implode(',', array_values(array_diff($before, $permissions))),
            ]));

            return $role->load('permissions');
        });
    }
}
