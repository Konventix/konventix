<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Coupons\LineDiscounts;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\OrderLineDiscount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The coupon allowances on the given brands' order lines, with their codes
 * (spec §9: the order page shows per-line discounts and codes under
 * `ViewOrders`). Argument `[0]` is the list of brand ULIDs — the row
 * authorization; an empty list reads nothing (ADR-0015 "Reads").
 *
 * @implements Query<OrderLineDiscount>
 */
final class OrderLineDiscountsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return LineDiscounts::rowsQuery()->whereIn('order_line_discounts.brand_id', $brandIds);
    }
}
