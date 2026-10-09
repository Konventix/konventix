<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Konventix\Commerce\Models\Cart;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * The payer rule for the Actions that receive a `CartLine` rather than the
 * `Cart` (change quantity, remove, restore): the line has no payer of its
 * own, so the payer is read off its cart row by key — one scalar query, no
 * lazy relation (models run strict), `withoutBrandScope()` because the
 * dispatcher may be asked from a worker with no brand in context. A system
 * actor passes without the query.
 */
trait ChecksCartPayer
{
    use ChecksPayer;

    private function mayActOnCartId(Actor $actor, string $cartId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $payer = Cart::withoutBrandScope()->whereKey($cartId)->value('payer_user_id');

        return $this->mayActAsPayer($actor, is_string($payer) ? $payer : null);
    }
}
