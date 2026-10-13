<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Konventix\Commerce\Models\Cart;

/**
 * **The parent `carts` row is locked before the first write to
 * `cart_lines`** (#233).
 *
 * On PostgreSQL a foreign key is not free: every INSERT, UPDATE or DELETE on
 * `cart_lines` makes the transaction take a `FOR KEY SHARE` lock on the
 * parent `carts` row, so that nobody can delete or re-key the cart the child
 * row points at. `Cart::touchExpiry()` then writes `expires_at` on that same
 * row at the end of the transaction, which needs `FOR NO KEY UPDATE`. Two
 * concurrent transactions on one cart therefore both hold `KEY SHARE` and
 * both ask to be raised to `NO KEY UPDATE`: neither can have it while the
 * other holds its share, Postgres raises SQLSTATE 40P01 and kills one of
 * them. It reproduced in `SalesWindowTest` during the night of 2026-09-08.
 *
 * Nothing locks `cart_lines` anywhere, so this was never two paths taking
 * two rows in opposite orders — it is one row, escalated. The fix is to take
 * the strong lock on the cart *first*: a transaction that already holds
 * `FOR UPDATE` on the parent needs nothing raised later, and a second one
 * waits at that lock instead of deadlocking behind it.
 *
 * `OpenCart::handle()` runs **outside** the transaction, so two concurrent
 * settlement requests of one buyer (a double-submitted form, a queue retry)
 * resolve the *same* cart row and really do arrive here together. The lock
 * therefore belongs inside the transaction that does the writing, not next
 * to the lookup that found the cart.
 *
 * **Order (0.24.2, #454).** `carts` (this lock), then `cart_lines`, then
 * `product_variants` through one conditional UPDATE as the last write
 * (`AdjustsVariantStockLast`). Variants are touched in `id` order when a
 * transaction holds several (`ExpireCarts`, `CancelUnpaidOrder`, the GDPR
 * erasure). This replaced the variant-first order of the three product
 * paths: a 1000-buyer rush on one variant measured 245 waits up to 19.7 s
 * on the variant row, and the sweep's cart-first order made the old pair an
 * inversion. Now every path agrees.
 */
trait LocksTheCartBeforeItsLines
{
    /**
     * The cart row, locked, as the first statement of the transaction that
     * writes this cart's lines. `withoutBrandScope()` because a queue worker
     * and the sweep reach these Actions with no brand in context (ADR-0010),
     * and the key is the cart the caller already resolved.
     *
     * Fails loudly rather than returning null: every caller holds a cart or
     * a `cart_lines` row whose non-nullable in-module foreign key points at
     * one, so a missing row here is a broken database, not a lost race.
     */
    private function lockCart(string $cartId): Cart
    {
        return Cart::withoutBrandScope()->whereKey($cartId)->lockForUpdate()->firstOrFail();
    }
}
