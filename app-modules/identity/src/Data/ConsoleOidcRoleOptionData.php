<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Platform\Models\Role;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A role the mapping editor offers (#534): an operator role (no brand) or a
 * brand role with its brand's name.
 */
#[TypeScript]
final class ConsoleOidcRoleOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $brandId,
        public readonly ?string $brandName,
    ) {}

    /**
     * @param  iterable<Role>  $roles
     * @param  array<string, string>  $brandNames  brand id => name
     * @return list<array<string, mixed>>
     */
    public static function ofRoles(iterable $roles, string $operatorId, array $brandNames): array
    {
        $rows = [];

        foreach ($roles as $role) {
            $rows[] = self::ofRole($role, $operatorId, $brandNames)->toArray();
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $brandNames  brand id => name
     */
    public static function ofRole(Role $role, string $operatorId, array $brandNames): self
    {
        $team = (string) $role->getAttribute('brand_id');
        $operatorRole = $team === $operatorId;

        return new self(
            id: (string) $role->getKey(),
            name: $role->displayName(),
            brandId: $operatorRole ? null : $team,
            brandName: $operatorRole ? null : ($brandNames[$team] ?? $team),
        );
    }
}
