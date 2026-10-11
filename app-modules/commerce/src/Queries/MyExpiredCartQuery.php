<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The signed-in payer's cart that the expiry sweep closed recently (#182,
 * WCAG 2.2.1): the cart page uses it to say "your reservation expired"
 * instead of showing a silently empty cart to a buyer who came back after
 * `ExpireCarts` ran. Only the payer's own carts, newest first, and only those
 * whose hold ran out within `RECENT_HOURS` — a cart expired last month is
 * history, not news.
 *
 * @implements Query<Cart>
 */
final class MyExpiredCartQuery implements Query
{
    /** How long after its deadline an expired cart still explains itself. */
    public const int RECENT_HOURS = 24;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $query = Cart::query();

        if ($actor->type !== ActorType::User) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('payer_user_id', $actor->id)
            ->where('status', CartStatus::Expired)
            ->where('expires_at', '>=', now()->subHours(self::RECENT_HOURS))
            ->latest('expires_at');
    }
}
