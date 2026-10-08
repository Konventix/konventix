<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Query;

/**
 * The order behind a payment a provider notification refers to, across
 * every brand (the stateless api surface resolves none, ADR-0010). System
 * only, like `WebhookPaymentsQuery`: a person gets an empty builder.
 *
 * @implements Query<Order>
 */
final class WebhookOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $query = Order::withoutBrandScope();

        return $actor->type === ActorType::System ? $query : $query->whereRaw('1 = 0');
    }
}
