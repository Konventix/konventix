<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use Carbon\CarbonInterface;
use Konventix\Commerce\Models\Product;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use RuntimeException;

/**
 * The pre-order deadline of a product has passed (D-COM-33): thrown by
 * `AddProductToCart` and `ChangeCartLineQuantity` when something is added or
 * more of it asked for, and by `PlaceOrderFromCart` for a line still in the
 * cart. The message is the buyer's: it names the product and the moment — on
 * the brand's clock, in the operator's date format — in the language of the
 * request, and the controller shows it as it stands.
 */
final class PreOrderClosedException extends RuntimeException
{
    public function __construct(public readonly string $productName, public readonly CarbonInterface $deadline, string $message)
    {
        parent::__construct($message);
    }

    public static function forProduct(Product $product, CarbonInterface $deadline): self
    {
        $when = app(OperatorDateTimeFormat::class)->dateTime($deadline, app(BrandTimezones::class)->for((string) $product->brand_id));

        return new self($product->name, $deadline, __('Pre-orders for “:product” closed on :deadline.', [
            'product' => $product->name,
            'deadline' => $when,
        ]));
    }
}
