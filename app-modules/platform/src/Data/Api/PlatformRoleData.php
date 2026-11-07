<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Models\Role;
use Spatie\LaravelData\Data;

/**
 * A role as the token API answers it (#741): the role page's own fields. The
 * team is a brand, or the operator (`operatorScope`); the capabilities are the
 * granted names; the members are people's account ids (an API token that holds
 * the role is not listed, as in the console). Names and addresses come from
 * the user search, never from here.
 */
final class PlatformRoleData extends Data
{
    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $memberIds
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $displayName,
        public readonly string $teamId,
        public readonly bool $operatorScope,
        public readonly ?string $defaultKey,
        public readonly bool $customized,
        public readonly array $permissions,
        public readonly array $memberIds,
    ) {}

    /** @param  list<string>  $memberIds */
    public static function ofModel(Role $role, array $memberIds, string $operatorId): self
    {
        $teamId = (string) $role->getAttribute('brand_id');

        return new self(
            id: (string) $role->getKey(),
            name: (string) $role->name,
            displayName: $role->displayName(),
            teamId: $teamId,
            operatorScope: $teamId === $operatorId,
            defaultKey: $role->default_key,
            customized: $role->customized_at !== null,
            permissions: array_values(array_map('strval', $role->permissions->pluck('name')->sort()->values()->all())),
            memberIds: $memberIds,
        );
    }
}
