<?php

declare(strict_types=1);

namespace Konventix\Identity\Support;

use Konventix\Identity\Data\UserRoleOptionData;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Queries\RolesQuery;

/**
 * The roles the account page offers to give a person (#800): the roles of
 * Konsole › Rollen (`RolesQuery`: the teams in the viewer's reach, an
 * operator's own team for an operator user), without the ones the person
 * already holds and without the ones the viewer could not give anyway because
 * they lack a capability the role grants (`GuardsRoleWrites::guardRoleHeld`).
 * The Action still decides; this only keeps the select from offering what it
 * would refuse. Empty for a viewer who may not run the role console's Query.
 */
final class UserRoleOptions
{
    /**
     * @param  list<string>  $heldRoleIds
     * @param  array<string, string>  $teamNames  brand names by id, the operator's team included
     * @return list<UserRoleOptionData>
     */
    public function for(ActionDispatcher $dispatcher, Actor $actor, array $heldRoleIds, array $teamNames): array
    {
        if (! $dispatcher->canQuery(RolesQuery::class)) {
            return [];
        }

        $options = [];

        /** @var Role $role */
        foreach ($dispatcher->query(RolesQuery::class)->with('permissions')->orderBy('name')->get() as $role) {
            if (in_array((string) $role->getKey(), $heldRoleIds, true)) {
                continue;
            }

            if (array_filter($role->permissions->pluck('name')->all(), fn (mixed $name): bool => ! $actor->can((string) $name)) !== []) {
                continue;
            }

            $team = (string) $role->getAttribute('brand_id');
            $options[] = new UserRoleOptionData(
                (string) $role->getKey(),
                Role::displayNameOf($role->name, $role->default_key, $role->customized_at),
                $teamNames[$team] ?? $team,
            );
        }

        return $options;
    }
}
