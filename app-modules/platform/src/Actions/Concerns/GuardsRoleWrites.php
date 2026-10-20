<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Permissions\PermissionCatalog;

/**
 * Shared by the role Actions (step-5 R58): a role's name is unique per team,
 * its capabilities exist and are grantable to its team (operator-only ones
 * never to a brand role), and a person reaches a team that is a brand of
 * their scope or, for an operator user, the operator team (R50).
 */
trait GuardsRoleWrites
{
    private function mayActOnTeam(Actor $actor, string $teamId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $scope = app(ConsoleScope::class);

        return $teamId !== ''
            && $scope->isResolved()
            && ($scope->allows($teamId) || ($scope->isOperatorUser() && $teamId === $scope->operatorId()));
    }

    private function guardName(string $brandId, string $name, ?string $ignoreRoleId): void
    {
        $exists = Role::query()
            ->where('brand_id', $brandId)
            ->where('name', $name)
            ->when($ignoreRoleId !== null, fn ($query) => $query->whereKeyNot($ignoreRoleId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => __('This brand already has a role with that name.')]);
        }
    }

    /**
     * An operator-scope role (its `brand_id` is an operator's id) may hold
     * anything declared; a brand role never holds an operator-only
     * capability (#163, D-CON-05).
     *
     * @param  list<string>  $permissions
     * @return list<Permission>
     */
    private function guardPermissions(array $permissions, string $scopeId): array
    {
        $catalog = app(PermissionCatalog::class);
        $declared = $catalog->all();
        $unknown = array_diff($permissions, $declared);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'permissions' => __('Unknown capabilities: :capabilities', ['capabilities' => implode(', ', $unknown)]),
            ]);
        }

        if (! Operator::query()->whereKey($scopeId)->exists()) {
            $marked = array_intersect($permissions, $catalog->operatorOnly());

            if ($marked !== []) {
                throw ValidationException::withMessages([
                    'permissions' => __('Operator-only capabilities cannot be granted to a brand role: :capabilities', ['capabilities' => implode(', ', $marked)]),
                ]);
            }
        }

        return array_map(
            fn (string $name): Permission => Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]),
            $permissions,
        );
    }
}
