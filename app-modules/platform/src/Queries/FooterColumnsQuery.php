<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The operator's footer columns, operator-wide and per brand; the caller narrows to a
 * brand (or to `brand_id` null) itself.
 *
 * @implements Query<FooterColumn>
 */
final class FooterColumnsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageFooterLinks;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return FooterColumn::query()->where('operator_id', app(OperatorContext::class)->current()?->getKey());
    }
}
