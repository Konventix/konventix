<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Illuminate\Support\Collection;
use Konventix\Platform\Models\Role;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One role card of the per-brand role screen with its permissions and holders.
 */
#[TypeScript]
final class RoleRowData extends Data
{
    /**
     * @param  list<string>  $permissions
     * @param  list<RoleMemberData>  $members
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $displayName,
        public readonly array $permissions,
        #[DataCollectionOf(RoleMemberData::class)]
        public readonly array $members,
        public readonly ?string $defaultKey,
        public readonly bool $customized,
    ) {}

    /**
     * @param  Collection<int, Role>|iterable<Role>  $roles
     * @param  array<string, list<string>>  $memberIdsByRole  holder ids per role id
     * @param  array<string, array{name?: string, email?: string, username?: string}>  $directory  `UserDirectory::namesFor()`
     * @return list<array<string, mixed>>
     */
    public static function ofRoles(iterable $roles, array $memberIdsByRole, array $directory): array
    {
        $rows = [];

        foreach ($roles as $role) {
            $members = [];

            foreach ($memberIdsByRole[(string) $role->getKey()] ?? [] as $memberId) {
                $members[] = RoleMemberData::ofDirectoryEntry($memberId, $directory[$memberId] ?? null);
            }

            $rows[] = (new self(
                (string) $role->getKey(),
                $role->name,
                $role->displayName(),
                array_values(array_map(strval(...), $role->permissions->pluck('name')->sort()->values()->all())),
                $members,
                $role->default_key,
                $role->customized_at !== null,
            ))->toArray();
        }

        return $rows;
    }
}
