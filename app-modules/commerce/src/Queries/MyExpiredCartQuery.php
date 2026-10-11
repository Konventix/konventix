<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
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
            // A buyer who checked out afterwards (a later cart that reached
            // checkout, or an order placed since the hold ran out) did not
            // lose anything: "your reservation expired" would be wrong.
            ->whereNotExists(fn ($later) => $later->select(DB::raw('1'))
                ->from('carts as later_carts')
                ->whereColumn('later_carts.payer_user_id', 'carts.payer_user_id')
                ->whereColumn('later_carts.brand_id', 'carts.brand_id')
                ->where('later_carts.status', CartStatus::CheckedOut->value)
                ->whereColumn('later_carts.created_at', '>', 'carts.created_at'))
            ->whereNotExists(fn ($orders) => $orders->select(DB::raw('1'))
                ->from('orders')
                ->whereColumn('orders.payer_user_id', 'carts.payer_user_id')
                ->whereColumn('orders.brand_id', 'carts.brand_id')
                ->whereColumn('orders.created_at', '>', 'carts.expires_at'))
            ->latest('expires_at');
    }
}
