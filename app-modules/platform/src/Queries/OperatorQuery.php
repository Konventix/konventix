<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The operator the request resolved to — nobody else's row.
 *
 * @implements Query<Operator>
 */
final class OperatorQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageOperator;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Operator::query()->whereKey(app(OperatorContext::class)->current()?->getKey());
    }
}
