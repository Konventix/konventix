<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\AdjustsVariantStockLast;
use Konventix\Commerce\Actions\Concerns\ChecksCartPayer;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\CartLine;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Removes one line from a cart (ADR-0047, Task 9) — and, since #219, the
 * two kinds part company here.
 *
 * **A product line is deleted, as it always was.** Its stock goes straight
 * back to the pool, which is the outcome anyone would want undone anyway,
 * and the way back is the product page the line links to: one click, and
 * nothing was lost in between. Holding stock open for an undo window would
 * mean refusing it to the next buyer for a line the first one just said
 * they did not want.
 *
 * **A registration line is soft-removed instead** — `removed_at` is
 * stamped, the row stays. This is the whole of #219's fix. The old
 * behaviour emitted `CartLineRemoved` right here, which cancelled the
 * registration behind the line in the same click: quota released, the seat
 * released, the buyer mailed, three seconds after they had confirmed it
 * and while their cart hold still had twenty minutes to run. An undo cannot
 * honestly reverse that, so the operator's decision (2026-09-22) was an
 * undo window rather than a confirmation dialog, and the only shape in
 * which an undo window is honest is one where **nothing irreversible
 * happens inside it**. The line stops counting — it leaves the list, the
 * totals, the cart badge and the checkout, because `Cart::lines()` filters
 * `removed_at` out — while the registration and its hold carry on
 * untouched.
 *
 * Who closes the window: nobody new. A soft-removed line rides the cart's
 * own `expires_at`, and the removal pushes that deadline the same
 * `LIFETIME_MINUTES` forward every other cart write does, so the buyer has
 * the full hold to change their mind. `RestoreCartLine` ends it early on an
 * undo; `ResolveRemovedCartLines` ends it when the buyer checks the rest of
 * the cart out; `ExpireCarts` ends it when the hold runs out — and the last
 * two are the ones that finally emit `CartLineRemoved`, so a removal nobody
 * undid still ends in a cancelled registration with the removal reason and
 * released quota. No second sweep exists, because the one that already owns
 * this cart's clock can carry it.
 *
 * The lock order (0.24.2): `carts`, then the `cart_lines` write, then the
 * variant's stock UPDATE last (`AdjustsVariantStockLast`).
 */
final class RemoveCartLine implements AuthorizesRows, AuthorizingAction
{
    use AdjustsVariantStockLast;
    use ChecksCartPayer;
    use LocksTheCartBeforeItsLines;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $line = $arguments[0] ?? null;

        return $line instanceof CartLine && $this->mayActOnCartId($actor, (string) $line->cart_id);
    }

    public function handle(CartLine $line): void
    {
        DB::transaction(function () use ($line): void {
            // Order: carts, cart_lines, product_variants (#233, 0.24.2).
            $cart = $this->lockCart($line->cart_id);

            // The caller's model may be stale (second tab, double submit):
            // re-read under the cart lock and release what is there now.
            $line = CartLine::withoutBrandScope()
                ->useWritePdo()
                ->where('cart_id', $cart->getKey())
                ->whereKey($line->getKey())
                ->first();

            if ($line === null) {
                return;
            }

            if ($line->kind === CartLineKind::Product) {
                $line->delete();
            } else {
                // #219: removed from the buyer's point of view, but still
                // holding what it held, so the undo has something to give back.
                $line->forceFill(['removed_at' => now()])->save();
            }

            $cart->touchExpiry();

            if ($line->kind === CartLineKind::Product) {
                $this->releaseVariantStockLast((string) $line->ref_id, $line->quantity);
            }
        });
    }
}
