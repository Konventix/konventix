<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\ProductCategory;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The heading a shop product sits under (F5a, D-COM-33), as a visitor sees
 * it: name and description. The shop lists its products already ordered by
 * the category's position, so the page only groups neighbours.
 */
#[TypeScript]
final class ShopCategoryData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $description,
    ) {}

    public static function ofModel(ProductCategory $category): self
    {
        return new self(
            id: $category->getKey(),
            name: $category->name,
            description: $category->description,
        );
    }
}
