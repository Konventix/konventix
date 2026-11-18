<?php

declare(strict_types=1);

namespace Konventix\Commerce\Search;

use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Users\AccountFootprintSource;

/**
 * The orders an account owes or paid, on the console's account page (#800),
 * read through the Orders page's own Query (`commerce.view-orders`).
 */
final class OrderFootprintSource implements AccountFootprintSource
{
    public function module(): string
    {
        return 'commerce';
    }

    public function key(): string
    {
        return 'orders';
    }

    public function label(): string
    {
        return __('Orders');
    }

    public function count(Actor $actor, string $userId, array $brandIds): ?int
    {
        $dispatcher = app(ActionDispatcher::class)->as($actor);

        if (! $dispatcher->canQuery(OrdersQuery::class)) {
            return null;
        }

        return $dispatcher->query(OrdersQuery::class, $brandIds)->where('payer_user_id', $userId)->count();
    }
}
