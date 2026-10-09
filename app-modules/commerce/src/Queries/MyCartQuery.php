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
 * The signed-in payer's own cart — the one finder behind the cart page, its
 * lines and the checkout (spec §3.2, Part D2). The payer predicate *is* the
 * row authorization (ADR-0015 "Reads"): another payer's cart on the same
 * brand is absent from the builder, so `first()` / `firstOrFail()` answer
 * null / 404 exactly as the controller's private finders did (#185). It
 * stays on `BelongsToBrand`'s ordinary scope — this runs only on a brand's
 * own host.
 *
 * Argument `[0]` (optional `bool $forCheckout`, default false):
 * - false: the open cart. Open only: a `checked_out` cart is not shown on
 *   the cart page even while its hold is alive (review 6 finding 1), and the
 *   line routes need an open cart.
 * - true: open **or** `checked_out`, newest first, because a double-submit or
 *   a retried checkout must still find the cart `PlaceOrderFromCart`'s
 *   idempotent branch resumes.
 *
 * Only a person (`ActorType::User`) is a payer: a system actor or an API
 * token reads nothing.
 *
 * @implements Query<Cart>
 */
final class MyCartQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $forCheckout = (bool) ($arguments[0] ?? false);
        $query = Cart::query();

        if ($actor->type !== ActorType::User) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('payer_user_id', $actor->id);

        return $forCheckout
            ? $query->whereIn('status', [CartStatus::Open, CartStatus::CheckedOut])->latest('updated_at')
            : $query->open();
    }
}
