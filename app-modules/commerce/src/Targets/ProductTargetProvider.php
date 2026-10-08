<?php

declare(strict_types=1);

namespace Konventix\Commerce\Targets;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Data\TargetOptionData;
use Konventix\Platform\Targets\TargetProvider;

/**
 * Commerce's `product` and `product_variant` kinds of Platform's target
 * registry (coupons spec §9, ADR-0066 §7.3), so the coupon editor can offer
 * "Con Shirt · XL" without anybody reading this module's tables.
 *
 * Only labelled variants are offered: a product without real variants
 * carries one implicit, unlabelled variant (`Product::isSoldOut()`'s
 * contract), and "the product" already means it. Every variant is still
 * *labelled*, so a coupon pointing at one keeps reading as itself.
 *
 * `withoutBrandScope()` throughout — the console asks from the admin host
 * (ADR-0029) — with the brand filter restated by hand.
 */
final class ProductTargetProvider implements TargetProvider
{
    public const string KIND_PRODUCT = 'product';

    public const string KIND_VARIANT = 'product_variant';

    public const array KINDS = [self::KIND_PRODUCT, self::KIND_VARIANT];

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return self::KINDS;
    }

    /**
     * A null brand lists every brand's products (as `EventTargetProvider` does).
     *
     * @return list<TargetOptionData>
     */
    public function optionsFor(?string $brandId): array
    {
        $products = Product::withoutBrandScope()
            ->when($brandId !== null, fn (Builder $query): Builder => $query->where('brand_id', $brandId))
            ->orderBy('name')
            ->get(['id', 'name']);

        $names = $products->pluck('name', 'id');

        $variants = ProductVariant::withoutBrandScope()
            ->whereIn('product_id', $products->modelKeys())
            ->whereNotNull('label')
            ->orderBy('position')
            ->get(['id', 'product_id', 'label']);

        return [
            ...$products->map(fn (Product $product): TargetOptionData => new TargetOptionData(
                kind: self::KIND_PRODUCT,
                id: (string) $product->getKey(),
                label: $product->name,
                group: __('Products'),
            ))->all(),
            ...$variants
                ->sortBy(fn (ProductVariant $variant): string => ($names[$variant->product_id] ?? '').'|'.$variant->label)
                ->map(fn (ProductVariant $variant): TargetOptionData => new TargetOptionData(
                    kind: self::KIND_VARIANT,
                    id: (string) $variant->getKey(),
                    label: ($names[$variant->product_id] ?? '?').' · '.$variant->label,
                    group: __('Product variants'),
                ))->all(),
        ];
    }

    public function labelFor(string $kind, string $id): ?string
    {
        if ($kind === self::KIND_PRODUCT) {
            /** @var string|null $name */
            $name = Product::withoutBrandScope()->whereKey($id)->value('name');

            return $name;
        }

        if ($kind !== self::KIND_VARIANT) {
            return null;
        }

        $variant = ProductVariant::withoutBrandScope()->whereKey($id)->first(['id', 'product_id', 'label']);

        if ($variant === null) {
            return null;
        }

        $name = (string) Product::withoutBrandScope()->whereKey($variant->product_id)->value('name');

        return $variant->label === null ? $name : $name.' · '.$variant->label;
    }
}
