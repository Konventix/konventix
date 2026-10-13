<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Exceptions\StockExhaustedException;
use Konventix\Commerce\Models\ProductVariant;

/**
 * **Stock moves last, by one conditional UPDATE** (#454, 0.24.2), the way
 * Registration consumes a quota (`ConsumesQuotas::consumeQuotasAtomically`).
 * The global lock order of the shop is `carts` (FOR UPDATE), then
 * `cart_lines`, then `product_variants`, variants in `id` order when a
 * transaction touches several (`ExpireCarts`, `CancelUnpaidOrder`, the GDPR
 * erasure). No transaction asks for a cart or a cart line while holding a
 * variant row. The variant row lock exists only from the UPDATE to the commit.
 *
 * The write connection is used explicitly (`selectOne(..., false)`): an
 * UPDATE ... RETURNING must never reach a read replica.
 */
trait AdjustsVariantStockLast
{
    /**
     * @return int units still available after the UPDATE
     */
    private function consumeVariantStockLast(ProductVariant $variant, int $quantity): int
    {
        // The brand condition stays explicit: the statement leaves the scope
        // (a queue worker or the admin host resolves no brand) but never the
        // row's own brand.
        $row = DB::selectOne(
            'update "product_variants" set "stock_consumed" = "stock_consumed" + ?, "updated_at" = ? '
            .'where "id" = ? and "brand_id" = ? and "stock_consumed" + ? <= "stock_capacity" '
            .'returning "stock_capacity" - "stock_consumed" as remaining',
            [$quantity, now()->toDateTimeString(), $variant->getKey(), $variant->brand_id, $quantity],
            false,
        );

        if ($row === null) {
            $fresh = ProductVariant::withoutBrandScope()->whereKey($variant->getKey())->first() ?? $variant;

            throw StockExhaustedException::forVariant($fresh);
        }

        return max(0, (int) $row->remaining);
    }

    /**
     * Floors at 0 like `ProductVariant::releaseStock()`.
     */
    private function releaseVariantStockLast(string $variantId, int $quantity): void
    {
        DB::update(
            'update "product_variants" set "stock_consumed" = greatest("stock_consumed" - ?, 0), "updated_at" = ? where "id" = ?',
            [max(0, $quantity), now()->toDateTimeString(), $variantId],
        );
    }
}
