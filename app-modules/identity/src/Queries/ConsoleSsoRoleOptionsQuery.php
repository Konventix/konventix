<?php

declare(strict_types=1);

namespace Konventix\Identity\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Identity\ConsoleSso\ConsoleRoleCatalog;
use Konventix\Identity\Enums\Permission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The roles the mapping editor offers (#534, R2): this operator's own and
 * its brands'. Off the console host, none.
 *
 * @implements Query<Role>
 */
final class ConsoleSsoRoleOptionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageConsoleSso;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operator = app(OperatorContext::class)->current();

        return $operator === null
            ? Role::query()->whereRaw('1 = 0')
            : app(ConsoleRoleCatalog::class)->rolesQuery($operator);
    }
}
