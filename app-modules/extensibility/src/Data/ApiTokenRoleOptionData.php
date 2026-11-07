<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Konventix\Platform\Data\Concerns\OfModels;
use Konventix\Platform\Models\Role;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A role an API token can be given, by its display name.
 */
#[TypeScript]
final class ApiTokenRoleOptionData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    public static function ofModel(Role $role): self
    {
        return new self((string) $role->getKey(), $role->displayName());
    }
}
