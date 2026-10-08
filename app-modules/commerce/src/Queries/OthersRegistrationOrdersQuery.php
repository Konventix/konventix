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
 * The orders of one registration (argument `[0]`) that are **not** the
 * actor's: somebody else's, or naming no payer. It is the inverse of
 * `MyRegistrationOrderQuery` and exists for one decision only —
 * `CheckoutController::cartHandoff()` must tell "this registration has no
 * order, look in the cart" from "this registration's order belongs to
 * somebody else, answer 404" (#185, `CheckoutAuthorizationTest`), because a
 * payer-scoped lookup alone makes both look the same. Read with `exists()`;
 * nothing of the rows ever reaches a page.
 *
 * @implements Query<Order>
 */
final class OthersRegistrationOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $orders = Order::query()
            ->where('settles_type', 'registration')
            ->where('settles_id', (string) ($arguments[0] ?? ''));

        if ($actor->type !== ActorType::User) {
            return $orders;
        }

        return $orders->where(fn (Builder $query): Builder => $query
            ->whereNull('payer_user_id')
            ->orWhere('payer_user_id', '!=', $actor->id));
    }
}
