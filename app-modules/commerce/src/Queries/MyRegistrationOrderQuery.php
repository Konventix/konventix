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
 * The payer's own orders that settle one registration, newest first
 * (argument `[0]`: the registration ULID `/pay/registration/{ulid}` carries —
 * the only identifier Registration's flow shares with Commerce, ADR-0006).
 * ADR-0036 makes "one order per registration" false and the payable one is
 * the newest; the id breaks a same-second tie deterministically (nit 41),
 * and `CommerceServiceProvider`'s settlement slot orders identically so the
 * two can never name different orders. The caller takes `first()`.
 *
 * @implements Query<Order>
 */
final class MyRegistrationOrderQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(MyOrdersQuery::class)->for($actor)
            ->where('settles_type', 'registration')
            ->where('settles_id', (string) ($arguments[0] ?? ''))
            ->latest('created_at')
            ->orderByDesc('id');
    }
}
