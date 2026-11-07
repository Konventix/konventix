<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Models\Role;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The role the capability editor works on, with the name of the scope it
 * belongs to.
 */
#[TypeScript]
final class RoleDetailData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $displayName,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly ?string $defaultKey,
        public readonly bool $customized,
    ) {}

    public static function ofRole(Role $role, string $brandId, string $brandName): self
    {
        return new self(
            (string) $role->getKey(),
            $role->name,
            $role->displayName(),
            $brandId,
            $brandName,
            $role->default_key,
            $role->customized_at !== null,
        );
    }
}
