<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;

/**
 * The roles a console group mapping may name (#534, R2): the operator's own
 * roles and the roles of its brands — every team the console resolves
 * (ADR-0029: the team id is the operator's ULID or a brand's).
 */
final class ConsoleRoleCatalog
{
    /**
     * @return list<string>
     */
    public function teamIds(Operator $operator): array
    {
        return [(string) $operator->getKey(), ...array_keys($this->brandNames($operator))];
    }

    /**
     * @return Builder<Role>
     */
    public function rolesQuery(Operator $operator): Builder
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->whereIn('brand_id', $this->teamIds($operator));
    }

    /**
     * @return array<string, string> brand id => name, by name
     */
    public function brandNames(Operator $operator): array
    {
        /** @var array<string, string> */
        return Brand::query()
            ->where('operator_id', $operator->getKey())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->map(strval(...))
            ->all();
    }
}
