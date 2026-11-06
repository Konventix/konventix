<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Data\Concerns\OfModels;
use Konventix\Platform\Models\Role;
use Spatie\LaravelData\Data;

/**
 * A role of a brand as the default-role sync answers it: id, name and the
 * default it came from.
 */
final class PlatformRoleSyncData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $defaultKey,
    ) {}

    public static function ofModel(Role $role): self
    {
        return new self((string) $role->getKey(), $role->name, $role->default_key);
    }
}
