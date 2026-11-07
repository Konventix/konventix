<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Models\Product;
use Spatie\LaravelData\Data;

/** One product in the token API's list (#744); the show answers {@see ProductData} with its variants. */
final class CommerceProductListData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly ?string $eventId,
        public readonly ?string $categoryId,
        public readonly string $name,
        public readonly string $slug,
        public readonly TaxClass $taxClass,
        public readonly string $unitAmountNet,
        public readonly PriceDisplay $priceDisplay,
        public readonly FulfillmentType $fulfillmentType,
        public readonly bool $published,
        public readonly ?string $updatedAt,
    ) {}

    public static function ofModel(Product $product): self
    {
        return new self(
            id: (string) $product->getKey(),
            brandId: (string) $product->brand_id,
            eventId: $product->event_id,
            categoryId: $product->category_id,
            name: $product->name,
            slug: $product->slug,
            taxClass: $product->tax_class,
            unitAmountNet: (string) $product->unit_amount_net,
            priceDisplay: $product->price_display,
            fulfillmentType: $product->fulfillment_type,
            published: $product->published_at !== null,
            updatedAt: $product->updated_at?->toIso8601String(),
        );
    }
}
