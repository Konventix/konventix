<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Illuminate\Support\Collection;
use Konventix\Commerce\Models\ProductCategory;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A category as the product editor's picker lists it (F5a): its id and name. */
#[TypeScript]
final class ProductCategoryOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    /** `of*`, never `from*` (.ai/rules/data.md). */
    public static function ofModel(ProductCategory $category): self
    {
        return new self(id: (string) $category->getKey(), name: $category->name);
    }

    /**
     * @param  Collection<int, ProductCategory>  $categories  in the order the shop lists them
     * @return list<self>
     */
    public static function ofModels(Collection $categories): array
    {
        return array_values($categories->map(static fn (ProductCategory $category): self => self::ofModel($category))->all());
    }
}
