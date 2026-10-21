<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Konventix\Commerce\Exceptions\PreOrderClosedException;
use Konventix\Commerce\Models\Product;

/**
 * The pre-order deadline (D-COM-33), asked wherever a product is put into a
 * cart or turned into an order: the product's own deadline, else its
 * category's default, else none. Shared by `AddProductToCart`,
 * `ChangeCartLineQuantity` (an increase) and `PlaceOrderFromCart`, so the
 * cart and the checkout can never disagree about whether a product may still
 * be ordered.
 */
trait GuardsPreOrderDeadline
{
    /**
     * @throws PreOrderClosedException
     */
    private function guardPreOrderOpen(Product $product): void
    {
        $deadline = $product->preOrderDeadline();

        if ($deadline !== null && now()->greaterThanOrEqualTo($deadline)) {
            throw PreOrderClosedException::forProduct($product, $deadline);
        }
    }
}
