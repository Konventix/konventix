<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\ProductCategory;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the category editor receives (F5a): the fields the form hydrates from
 * and how many products the category holds, so the page can say why a delete
 * is refused.
 */
#[TypeScript]
final class ProductCategoryData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $name,
        public readonly string $slug,
        public readonly int $position,
        public readonly ?string $description,
        /** ISO-8601 instant; the editor turns it into a wall clock in the reader's zone. */
        public readonly ?string $defaultPreOrderDeadlineAt,
        public readonly int $productCount,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     */
    public static function ofModel(ProductCategory $category, string $brandName, int $productCount): self
    {
        return new self(
            id: $category->getKey(),
            brandId: $category->brand_id,
            brandName: $brandName,
            name: $category->name,
            slug: $category->slug,
            position: $category->position,
            description: $category->description,
            defaultPreOrderDeadlineAt: $category->default_pre_order_deadline_at?->toIso8601String(),
            productCount: $productCount,
        );
    }
}
