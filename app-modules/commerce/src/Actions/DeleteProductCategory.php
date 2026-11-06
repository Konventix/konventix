<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Deletes a product category (F5a), refusing while any product still belongs
 * to it. The refusal is deliberate and the foreign key has no `ON DELETE SET
 * NULL`: a category's default pre-order deadline would silently stop applying
 * to its products, and goods that were closed for ordering would open again
 * the moment the category went. Move the products first.
 */
final class DeleteProductCategory implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(ProductCategory $category): void
    {
        DB::transaction(function () use ($category): void {
            $held = Product::withoutBrandScope()
                ->where('category_id', $category->getKey())
                ->exists();

            if ($held) {
                throw ValidationException::withMessages([
                    'category' => __('This category still holds products and cannot be deleted. Move them to another category first.'),
                ]);
            }

            $category->delete();
            CommerceActionRecorded::dispatch('commerce.product-category.deleted', (string) $category->getKey(), (string) $category->brand_id);
        });
    }
}
