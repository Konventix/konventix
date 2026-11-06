<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\AdjustsVariantStockLast;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Actions\Concerns\GuardsPreOrderDeadline;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Exceptions\PreOrderClosedException;
use Konventix\Commerce\Exceptions\StockExhaustedException;
use Konventix\Commerce\Fulfillment\CartFulfillment;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Adds a quantity of one `ProductVariant` to a cart, consuming its stock
 * the moment it lands (ADR-0047 point 2 — stock is a quota, held from the
 * moment it is reserved, not from checkout). A second add of the same
 * variant merges into the existing line rather than creating a duplicate,
 * mirroring an order's one-line-per-item shape.
 *
 * Runs on the brand's own host (the shop, Task 11), so the ordinary
 * brand-scoped query reads the variant — unlike the sweep and the admin
 * console, which escape the scope deliberately (`app-modules-src.md`). The
 * stock itself moves last, by one conditional UPDATE (`AdjustsVariantStockLast`).
 *
 * `$quantity` is a delta for *this call*, not a target total: adding 3 then
 * 2 of the same variant consumes 5 and leaves one line at quantity 5.
 *
 * **The pre-order deadline** (D-COM-33) is checked first, before any lock: a
 * product whose deadline has passed (its own, else its category's default)
 * is refused with `PreOrderClosedException`. **The deposit** (D-COM-26) is
 * snapshotted per unit on a new line like the price is (`effectiveDepositGross()`,
 * the variant's own amount over the product's, VAT included — D-COM-34); a
 * second add merges into the line and keeps the snapshot it was created with.
 *
 * **The fulfillment rule** (F5b, D-COM-21, ADR-0087): the product must be
 * orderable by the payer — never `shipping`; for `pickup_at_event` an event
 * with exactly one pickup point and a valid ticket of the payer's to it
 * (`TicketHolding`), asked before any lock — and it must share the cart's one
 * fulfillment target, asked under the cart's row lock so two concurrent adds
 * of different types cannot both land. Either refusal is a
 * `FulfillmentRefusedException` whose message the controller shows.
 */
final class AddProductToCart implements AuthorizesRows, AuthorizingAction
{
    use AdjustsVariantStockLast;
    use ChecksPayer;
    use GuardsPreOrderDeadline;
    use LocksTheCartBeforeItsLines;

    /**
     * The most of one variant a cart line may hold (#693 review S3): the
     * same ten `AddToCartData` and `CartLineQuantityData` allow per request.
     * Repeating the add merged into the line without bound, so a script could
     * park a variant's whole stock in a cart; the line total is what is capped.
     */
    public const int MAX_LINE_QUANTITY = 10;

    public function __construct(private readonly CartFulfillment $fulfillment) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $cart = $arguments[0] ?? null;

        return $cart instanceof Cart && $this->mayActAsPayer($actor, (string) $cart->payer_user_id);
    }

    /**
     * @throws FulfillmentRefusedException
     * @throws PreOrderClosedException
     * @throws StockExhaustedException
     */
    public function handle(Cart $cart, ProductVariant $variant, int $quantity): CartLine
    {
        // Cheap pre-check outside the transaction: a sold-out add takes no
        // lock and writes nothing. The conditional UPDATE below is the
        // arbiter; this read only keeps the rush from queueing on the cart.
        $fresh = ProductVariant::query()
            ->with('product')
            ->whereKey($variant->getKey())
            ->firstOrFail();

        $this->guardPreOrderOpen($fresh->product);
        $this->fulfillment->guardOrderable($fresh->product, (string) $cart->payer_user_id);

        if (! $fresh->hasStockFor($quantity)) {
            throw StockExhaustedException::forVariant($fresh);
        }

        return DB::transaction(function () use ($cart, $fresh, $quantity): CartLine {
            // Global order (#233, 0.24.2): carts, cart_lines, product_variants.
            $this->lockCart($cart->getKey());

            // D-COM-21: one fulfillment target per cart, under the lock.
            $this->fulfillment->guardJoins($cart, $fresh->product);

            $line = CartLine::query()
                ->where('cart_id', $cart->getKey())
                ->where('kind', CartLineKind::Product)
                ->where('ref_id', $fresh->getKey())
                ->first();

            if ($line !== null) {
                if ($line->quantity + $quantity > self::MAX_LINE_QUANTITY) {
                    throw ValidationException::withMessages([
                        'quantity' => __('You can have at most :max of one item in your cart. Check out first, then order more.', ['max' => self::MAX_LINE_QUANTITY]),
                    ]);
                }

                $line->quantity += $quantity;
                $line->save();
            } else {
                $line = new CartLine([
                    'cart_id' => $cart->getKey(),
                    'kind' => CartLineKind::Product,
                    'ref_id' => $fresh->getKey(),
                    'label' => $fresh->label === null
                        ? $fresh->product->name
                        : "{$fresh->product->name} — {$fresh->label}",
                    'quantity' => $quantity,
                    'unit_amount_net' => $fresh->effectiveUnitAmountNet(),
                    'deposit_gross' => $fresh->effectiveDepositGross(),
                    'tax_class' => $fresh->product->tax_class,
                    'position' => $cart->lines()->count(),
                ]);
                $line->brand_id = $cart->brand_id;
                $line->save();
            }

            $cart->touchExpiry();

            // Last: the variant row lock lives from here to the commit. A
            // refusal throws and rolls the line back.
            $remaining = $this->consumeVariantStockLast($fresh, $quantity);

            if ($remaining === 0) {
                event(new StockExhausted(
                    variantId: $fresh->getKey(),
                    productId: $fresh->product_id,
                    brandId: $fresh->brand_id,
                    exhaustedAt: now()->toIso8601String(),
                ));
            }

            return $line;
        });
    }
}
