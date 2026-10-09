<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in payer's own orders on this brand (ADR-0044) — the one rule
 * every buyer read of an order starts from. A participant operation (spec
 * D2): `Capability::Authenticated`, and the row rule is the builder: only
 * rows whose `payer_user_id` is the actor, so somebody else's order, an
 * order that names no payer (a manual booking, or one placed before
 * ADR-0044) and another brand's order (the ordinary brand scope, ADR-0010)
 * are simply absent — the controller's `first()`/`findOrFail()` then answers
 * 404 exactly as `abortUnlessPayer()` did (#185). An actor that is not a
 * person owns no orders.
 *
 * @implements Query<Order>
 */
final class MyOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        if ($actor->type !== ActorType::User) {
            return Order::query()->whereKey([]);
        }

        return Order::query()->where('payer_user_id', $actor->id);
    }
}
