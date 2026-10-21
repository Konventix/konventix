<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\AdjustsVariantStockLast;
use Konventix\Commerce\Actions\Concerns\ChecksCartPayer;
use Konventix\Commerce\Actions\Concerns\GuardsPreOrderDeadline;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Exceptions\PreOrderClosedException;
use Konventix\Commerce\Exceptions\StockExhaustedException;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use LogicException;

/**
 * Changes a product line's quantity, consuming or releasing the delta
 * against the variant's stock by one conditional UPDATE as the last write
 * (ADR-0047, Task 9; `AdjustsVariantStockLast`).
 *
 * Product lines only — a registration line's quantity is always one, fixed
 * by the registration itself, so this refuses with a `LogicException` a
 * controller translates to a 422 rather than silently doing nothing.
 *
 * An increase is a new order for the product and so honours the pre-order
 * deadline (D-COM-33, `PreOrderClosedException`); a decrease never does —
 * giving units back is always allowed.
 */
final class ChangeCartLineQuantity implements AuthorizesRows, AuthorizingAction
{
    use AdjustsVariantStockLast;
    use ChecksCartPayer;
    use GuardsPreOrderDeadline;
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

    /**
     * @throws PreOrderClosedException
     * @throws StockExhaustedException
     */
    public function handle(CartLine $line, int $quantity): CartLine
    {
        if ($line->kind !== CartLineKind::Product) {
            throw new LogicException('Only a product cart line supports a quantity change.');
        }

        $variant = ProductVariant::query()->with('product')->whereKey($line->ref_id)->firstOrFail();

        if ($quantity > $line->quantity) {
            $this->guardPreOrderOpen($variant->product);
        }

        // Cheap pre-check for an increase: a sold-out change takes no lock.
        if ($quantity > $line->quantity && ! $variant->hasStockFor($quantity - $line->quantity)) {
            throw StockExhaustedException::forVariant($variant);
        }

        return DB::transaction(function () use ($line, $quantity, $variant): CartLine {
            // Order: carts, cart_lines, product_variants (#233, 0.24.2).
            $this->lockCart($line->cart_id);

            // The cart lock serialises this buyer's writes, so the delta is
            // computed against the line as it is now.
            $line->refresh();
            $delta = $quantity - $line->quantity;

            $line->quantity = $quantity;
            $line->save();

            $line->cart->touchExpiry();

            if ($delta > 0) {
                if ($this->consumeVariantStockLast($variant, $delta) === 0) {
                    event(new StockExhausted(
                        variantId: $variant->getKey(),
                        productId: $variant->product_id,
                        brandId: $variant->brand_id,
                        exhaustedAt: now()->toIso8601String(),
                    ));
                }
            } elseif ($delta < 0) {
                $this->releaseVariantStockLast((string) $variant->getKey(), abs($delta));
            }

            return $line;
        });
    }
}
