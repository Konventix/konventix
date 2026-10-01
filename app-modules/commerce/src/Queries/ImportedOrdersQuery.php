<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Actions\Imports\ImportOrder;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;

/**
 * The orders one source imported into one brand, with the reference they
 * came in under.
 *
 * @implements Query<Order>
 */
final class ImportedOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        [$source, $brandId] = $arguments;

        return Order::query()
            ->join('external_references as r', 'r.entity_id', '=', 'orders.id')
            ->where('r.entity_type', ImportOrder::ENTITY)
            ->where('r.source', $source)
            ->where('r.brand_id', $brandId)
            ->where('orders.brand_id', $brandId)
            ->select('orders.*', 'r.reference')
            ->orderBy('orders.id');
    }
}
