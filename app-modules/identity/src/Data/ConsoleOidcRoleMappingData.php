<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of the group → role mapping as the editor sends and shows it
 * (#534). The brand is derived from the role on save (R2).
 */
#[TypeScript]
final class ConsoleOidcRoleMappingData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $group,
        public readonly string $roleId,
    ) {}

    public static function ofModel(ConsoleOidcRoleMapping $mapping): self
    {
        return new self(group: $mapping->group, roleId: $mapping->role_id);
    }
}
