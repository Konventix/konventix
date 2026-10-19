<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\ConsoleSso\ConsoleRoleCatalog;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The console's group → role mapping (#534), without lines whose role has
 * been deleted since (R1). Operator-only capability; off the console host
 * the list is empty.
 *
 * @implements Query<ConsoleOidcRoleMapping>
 */
final class ConsoleOidcRoleMappingsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageConsoleSso;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operator = app(OperatorContext::class)->current();

        if ($operator === null) {
            return ConsoleOidcRoleMapping::query()->whereRaw('1 = 0');
        }

        return ConsoleOidcRoleMapping::query()
            ->whereIn('role_id', app(ConsoleRoleCatalog::class)->rolesQuery($operator)->select('id'));
    }
}
