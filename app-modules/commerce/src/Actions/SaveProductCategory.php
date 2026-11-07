<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Data\SaveProductCategoryData;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Brand;

/**
 * Creates or updates a product category (F5a, D-COM-33). Gated like the
 * products (`commerce.manage-products`): the brand (argument 0) must be one
 * the console scope allows, and an existing category (argument 1) must belong
 * to that very brand — the operator's explicit brand choice never moves a
 * category between brands. The slug is unique per brand.
 */
final class SaveProductCategory implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brand = $arguments[0] ?? null;
        $category = $arguments[1] ?? null;

        if (! $brand instanceof Brand || ! $this->mayActOnBrand($actor, (string) $brand->getKey())) {
            return false;
        }

        return $category === null
            || ($this->mayActOnRows($actor, [$category])
                && (string) ($category->getAttributes()['brand_id'] ?? '') === (string) $brand->getKey());
    }

    public function handle(Brand $brand, ?ProductCategory $category, SaveProductCategoryData $data): ProductCategory
    {
        return DB::transaction(function () use ($brand, $category, $data): ProductCategory {
            $taken = ProductCategory::withoutBrandScope()
                ->where('brand_id', $brand->getKey())
                ->where('slug', $data->slug)
                ->when($category !== null, fn ($query) => $query->whereKeyNot($category?->getKey()))
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages(['slug' => __('This brand already has a category with that slug.')]);
            }

            $model = $category ?? new ProductCategory;

            // The admin host resolves no brand, so BelongsToBrand has nothing
            // to stamp on a new row — the brand is the operator's explicit
            // choice (mirrors SaveProduct).
            if ($category === null) {
                $model->brand_id = $brand->getKey();
            }

            $model->fill([
                'name' => $data->name,
                'slug' => $data->slug,
                'position' => $data->position,
                'description' => $data->description,
                'default_pre_order_deadline_at' => $data->defaultPreOrderDeadlineInstant(),
            ]);
            $model->save();

            CommerceActionRecorded::dispatch('commerce.product-category.saved', (string) $model->getKey(), (string) $brand->getKey(), ['created' => $category === null]);

            return $model->refresh();
        });
    }
}
