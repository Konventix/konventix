<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * One of the payer's own orders, by id, with its lines (argument `[0]`: the
 * order ULID from the URL). The ULID addresses the order; `MyOrdersQuery`
 * authorizes it (#185) — another payer's id is an empty builder, which the
 * pay pages and "my orders" turn into the 404 they always answered.
 *
 * @implements Query<Order>
 */
final class MyOrderQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(MyOrdersQuery::class)->for($actor)
            ->with('lines')
            ->whereKey((string) ($arguments[0] ?? ''));
    }
}
