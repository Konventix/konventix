<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The capabilities one module declares, as the role editor lists them.
 */
#[TypeScript]
final class PermissionGroupData extends Data
{
    /**
     * @param  list<string>  $permissions
     */
    public function __construct(
        public readonly string $module,
        public readonly array $permissions,
    ) {}

    /**
     * @param  array<string, list<string>>  $grouped  permissions per module, as `PermissionCatalog::grouped()`
     * @return list<array<string, mixed>>
     */
    public static function ofGrouped(array $grouped): array
    {
        $groups = [];

        foreach ($grouped as $module => $permissions) {
            $groups[] = (new self((string) $module, $permissions))->toArray();
        }

        return $groups;
    }
}
