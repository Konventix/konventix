<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Database\Factories\ProductCategoryFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A heading of the shop (F5a, D-COM-33): a brand-owned entity of its own, so
 * a brand can order and describe what it sells without a product carrying
 * the grouping. A product belongs to at most one category
 * (`products.category_id`); the shop lists the categories by `position` and
 * the products without one under a default heading at the end.
 *
 * `default_pre_order_deadline_at` is the deadline every product of the
 * category inherits unless it names one of its own (the product wins). It is
 * an instant, like a registration type's sales window.
 *
 * Tax stays on the product (D-COM-33): drinks at 19 % and food at 7 % can
 * share a category.
 *
 * Note for F5b: the fulfillment type is meant to become a product attribute
 * next to `age_restriction` (a nullable column on `products`, not a column
 * of the category) — see SPEC.md "Product categories".
 *
 * @property string $id
 * @property string $brand_id
 * @property string $name
 * @property string $slug
 * @property int $position
 * @property string|null $description
 * @property Carbon|null $default_pre_order_deadline_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ProductCategory extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<ProductCategoryFactory> */
    use HasFactory, HasUlids;

    /**
     * Explicit nulls, so a freshly made instance can be read under strict
     * models before it is refreshed (see `OrderLine`).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'position' => 0,
        'description' => null,
        'default_pre_order_deadline_at' => null,
    ];

    protected $fillable = [
        'name',
        'slug',
        'position',
        'description',
        'default_pre_order_deadline_at',
    ];

    /**
     * Within-module foreign key (ADR-0014 forbids one only across modules).
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'default_pre_order_deadline_at' => 'datetime',
        ];
    }

    protected static function newFactory(): ProductCategoryFactory
    {
        return ProductCategoryFactory::new();
    }
}
