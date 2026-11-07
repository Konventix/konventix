<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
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

    /**
     * Assigning a role hands over everything it grants, so a person assigns
     * only a role whose every capability they hold themselves (#734, the
     * #695 rule on the other side of the door): otherwise a role manager
     * could give themselves or anyone a stronger role than their own. What
     * is already assigned stays. A system actor, and a call with no actor in
     * context (sync and import write through `handle()` directly), are not
     * constrained. Taking a role away is the same rule (R2, `$revoking`).
     */
    private function guardRoleHeld(Role $role, bool $revoking = false): void
    {
        $actor = app(ActorContext::class)->current();

        if ($actor === null || $actor->type === ActorType::System) {
            return;
        }

        $notHeld = array_values(array_filter(
            array_map('strval', $role->permissions()->pluck('name')->all()),
            fn (string $name): bool => ! $actor->can($name),
        ));

        if ($notHeld !== []) {
            throw ValidationException::withMessages([
                'user_id' => $revoking
                    ? __('You can only take away a role whose capabilities you hold yourself: :capabilities', ['capabilities' => implode(', ', $notHeld)])
                    : __('You can only assign a role whose capabilities you hold yourself: :capabilities', ['capabilities' => implode(', ', $notHeld)]),
            ]);
        }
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
     * A person grants only what they hold themselves (#695): a role editor
     * must not mint a role stronger than they are. What the role already has
     * (`$existing`) stays when an editor who lacks it saves, so editing never
     * strips a grant. The actor is the one the dispatcher is running the
     * Action for; a system actor, and a call with no actor in context (sync
     * and materialization write roles directly, never through here), are not
     * constrained.
     *
     * Only checks: it writes nothing, so a dry run (#741) can run every guard
     * and stop before {@see self::permissionRows()}.
     *
     * @param  list<string>  $permissions
     * @param  list<string>  $existing  Capabilities the role already holds.
     */
    private function guardPermissions(array $permissions, string $scopeId, array $existing = []): void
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

        $actor = app(ActorContext::class)->current();

        if ($actor !== null && $actor->type !== ActorType::System) {
            $notHeld = array_values(array_filter(
                array_diff($permissions, $existing),
                fn (string $name): bool => ! $actor->can($name),
            ));

            if ($notHeld !== []) {
                throw ValidationException::withMessages([
                    'permissions' => __('You can only grant capabilities you hold yourself: :capabilities', ['capabilities' => implode(', ', $notHeld)]),
                ]);
            }

            // The same rule turned around (R1): taking a capability away from a role
            // is a write on something the actor may be weaker than, so a capability
            // they do not hold is not theirs to strip either. An actor who holds
            // everything the role has is unaffected.
            $stripped = array_values(array_filter(
                array_diff($existing, $permissions),
                fn (string $name): bool => ! $actor->can($name),
            ));

            if ($stripped !== []) {
                throw ValidationException::withMessages([
                    'permissions' => __('You can only remove capabilities you hold yourself: :capabilities', ['capabilities' => implode(', ', $stripped)]),
                ]);
            }
        }
    }

    /**
     * The rows for names that passed `guardPermissions()`; a name no row
     * exists for yet is created, as `permissions:sync` would.
     *
     * @param  list<string>  $permissions
     * @return list<Permission>
     */
    private function permissionRows(array $permissions): array
    {
        return array_map(
            fn (string $name): Permission => Permission::query()->firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]),
            $permissions,
        );
    }

    /**
     * What a role would look like after a dry-run write (#741), without a row
     * or a cache entry: spatie's cache is built from the database, and a
     * rolled-back grant read into it inside the dry run's transaction would
     * outlive the rollback. The capability names ride on the relation.
     *
     * @param  list<string>  $permissions
     */
    private function simulatedRole(Role $role, array $permissions): Role
    {
        return $role->setRelation('permissions', new Collection(array_map(
            static fn (string $name): Permission => (new Permission)->forceFill(['name' => $name, 'guard_name' => 'web']),
            $permissions,
        )));
    }
}
