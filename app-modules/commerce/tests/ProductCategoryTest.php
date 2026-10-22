<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * F5a (D-COM-33): product categories as their own brand-scoped entity — the
 * console CRUD under the products' capabilities, ordering by position, the
 * brand rule, and a product belonging to at most one category of its own
 * brand. Helper names are prefixed `productCategory*` (Pest helpers are
 * process-global, .ai/rules/tests.md); `commerceOperator()` and `productOf()`
 * live in this module's Helpers.php.
 */
const PRODUCT_CATEGORY_HOST = 'http://admin.commerce.test';

/**
 * @return array<string, mixed>
 */
function productCategoryPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Drinks',
        'slug' => 'drinks',
        'position' => 1,
        'description' => null,
        'defaultPreOrderDeadlineAt' => null,
    ], $overrides);
}

/**
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function productCategoryConsole(?array $permissions = null): array
{
    return commerceOperator($permissions ?? ['platform.access-admin', 'commerce.view-products', 'commerce.manage-products']);
}

it('lists the categories in position order, narrowed to the chosen brand', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-list']);
    $other = Brand::factory()->for($operator)->create(['slug' => 'pc-list-other']);

    ProductCategory::factory()->atPosition(2)->create(['brand_id' => $brand->getKey(), 'name' => 'Food', 'slug' => 'food']);
    ProductCategory::factory()->atPosition(1)->create(['brand_id' => $brand->getKey(), 'name' => 'Drinks', 'slug' => 'drinks']);
    ProductCategory::factory()->create(['brand_id' => $other->getKey(), 'name' => 'Elsewhere', 'slug' => 'elsewhere']);

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST.'/admin/product-categories?brand='.$brand->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/product-categories/Index')
            ->has('categories.data', 2)
            ->where('categories.data.0.name', 'Drinks')
            ->where('categories.data.1.name', 'Food'));
});

it('counts the products of each category on the list', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-count']);
    $category = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'beer']);
    productOf($brand, ['category_id' => $category->getKey()]);
    productOf($brand, ['category_id' => $category->getKey()]);
    productOf($brand);

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST.'/admin/product-categories?brand='.$brand->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('categories.data.0.productCount', 2));
});

it('creates a category for the selected brand', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-create']);

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST.'/admin/selection', ['brandId' => $brand->getKey(), 'eventId' => null])
        ->assertRedirect();

    $this->actingAs($admin)
        ->post(PRODUCT_CATEGORY_HOST.'/admin/product-categories', productCategoryPayload(['description' => 'Cold ones']))
        ->assertRedirect();

    $category = ProductCategory::withoutBrandScope()->where('brand_id', $brand->getKey())->sole();

    expect($category->name)->toBe('Drinks')
        ->and($category->slug)->toBe('drinks')
        ->and($category->position)->toBe(1)
        ->and($category->description)->toBe('Cold ones')
        ->and($category->default_pre_order_deadline_at)->toBeNull();
});

it('refuses to create a category when no brand is selected', function (): void {
    [, $admin] = productCategoryConsole();

    $this->actingAs($admin)
        ->post(PRODUCT_CATEGORY_HOST.'/admin/product-categories', productCategoryPayload())
        ->assertSessionHasErrors('brand');
});

it('refuses a duplicate slug on one brand but allows it on another', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-dup']);
    $other = Brand::factory()->for($operator)->create(['slug' => 'pc-dup-other']);
    ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'drinks']);
    $second = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'food']);

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$second->getKey()}", productCategoryPayload(['slug' => 'drinks']))
        ->assertSessionHasErrors('slug');

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST.'/admin/selection', ['brandId' => $other->getKey(), 'eventId' => null]);
    $this->actingAs($admin)
        ->post(PRODUCT_CATEGORY_HOST.'/admin/product-categories', productCategoryPayload(['slug' => 'drinks']))
        ->assertSessionHasNoErrors();

    expect(ProductCategory::withoutBrandScope()->where('brand_id', $other->getKey())->where('slug', 'drinks')->exists())->toBeTrue();
});

it('updates a category and stores its default deadline as a UTC instant', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-update']);
    $category = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'old']);

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}", productCategoryPayload([
            'name' => 'Beer',
            'slug' => 'beer',
            'position' => 7,
            'defaultPreOrderDeadlineAt' => '2026-11-10T20:00:00+02:00',
        ]))
        ->assertRedirect();

    $category = ProductCategory::withoutBrandScope()->findOrFail($category->getKey());

    expect($category->name)->toBe('Beer')
        ->and($category->position)->toBe(7)
        ->and($category->default_pre_order_deadline_at?->utc()->toIso8601String())->toBe('2026-11-10T18:00:00+00:00');
});

it('deletes an empty category and refuses one that still holds products', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-delete']);
    $empty = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'empty']);
    $held = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'held']);
    $product = productOf($brand, ['category_id' => $held->getKey()]);

    $this->actingAs($admin)
        ->delete(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$held->getKey()}")
        ->assertSessionHasErrors('category');

    expect(ProductCategory::withoutBrandScope()->whereKey($held->getKey())->exists())->toBeTrue();

    $this->actingAs($admin)
        ->delete(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$empty->getKey()}")
        ->assertRedirect();

    expect(ProductCategory::withoutBrandScope()->whereKey($empty->getKey())->exists())->toBeFalse();

    // The refusal left the product exactly where it was.
    expect(Product::withoutBrandScope()->findOrFail($product->getKey())->category_id)->toBe($held->getKey());
});

it('treats a category of a brand outside the console scope as not found', function (): void {
    [, $admin] = productCategoryConsole();
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'pc-foreign']);
    $category = ProductCategory::factory()->create(['brand_id' => $foreign->getKey(), 'slug' => 'foreign']);

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}/edit")
        ->assertNotFound();

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}", productCategoryPayload())
        ->assertNotFound();

    $this->actingAs($admin)
        ->delete(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}")
        ->assertNotFound();

    expect(ProductCategory::withoutBrandScope()->whereKey($category->getKey())->exists())->toBeTrue();
});

it('lets a viewer read the categories and refuses every write with 403', function (): void {
    [$operator, $admin] = productCategoryConsole(['platform.access-admin', 'commerce.view-products']);
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-viewer']);
    $category = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'viewable']);

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST.'/admin/product-categories')
        ->assertOk();

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}/edit")
        ->assertOk();

    $this->actingAs($admin)
        ->post(PRODUCT_CATEGORY_HOST.'/admin/product-categories', productCategoryPayload())
        ->assertForbidden();

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}", productCategoryPayload())
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete(PRODUCT_CATEGORY_HOST."/admin/product-categories/{$category->getKey()}")
        ->assertForbidden();
});

it('refuses the whole console to a user without the view capability', function (): void {
    [, $admin] = productCategoryConsole(['platform.access-admin']);

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST.'/admin/product-categories')
        ->assertForbidden();
});

it('scopes categories to the resolved brand on a brand host', function (): void {
    $brand = $this->withBrand();
    $mine = ProductCategory::factory()->create(['slug' => 'mine']);
    ProductCategory::factory()->create(['brand_id' => Brand::factory()->create()->getKey(), 'slug' => 'theirs']);

    expect(ProductCategory::query()->pluck('id')->all())->toBe([$mine->getKey()])
        ->and($mine->brand_id)->toBe($brand->getKey());
});

it('puts a product into a category of its own brand and refuses another brand\'s', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-product']);
    $other = Brand::factory()->for($operator)->create(['slug' => 'pc-product-other']);
    $own = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'slug' => 'own']);
    $foreign = ProductCategory::factory()->create(['brand_id' => $other->getKey(), 'slug' => 'foreign']);
    $product = productOf($brand);

    $payload = fn (string $categoryId): array => [
        'name' => 'Beer', 'slug' => 'beer', 'description' => null, 'eventId' => null, 'imageMediaId' => null,
        'taxClass' => 'standard', 'unitAmountNet' => '1.00', 'priceDisplay' => 'gross', 'published' => false,
        'stockCapacity' => 10, 'variants' => [], 'categoryId' => $categoryId,
    ];

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST."/admin/products/{$product->getKey()}", $payload($own->getKey()))
        ->assertSessionHasNoErrors();

    expect(Product::withoutBrandScope()->findOrFail($product->getKey())->category_id)->toBe($own->getKey());

    $this->actingAs($admin)
        ->put(PRODUCT_CATEGORY_HOST."/admin/products/{$product->getKey()}", $payload($foreign->getKey()))
        ->assertSessionHasErrors('categoryId');

    expect(Product::withoutBrandScope()->findOrFail($product->getKey())->category_id)->toBe($own->getKey());
});

it('refuses the category of another brand in SaveProduct itself, not only in the form', function (): void {
    $brand = $this->withBrand();
    $foreign = ProductCategory::factory()->create(['brand_id' => Brand::factory()->create()->getKey(), 'slug' => 'f']);

    $data = SaveProductData::from([
        'name' => 'Beer', 'slug' => 'beer', 'description' => null, 'eventId' => null, 'imageMediaId' => null,
        'taxClass' => 'standard', 'unitAmountNet' => '1.00', 'priceDisplay' => 'gross', 'published' => false,
        'stockCapacity' => 10, 'variants' => [], 'categoryId' => $foreign->getKey(),
    ]);

    expect(fn () => app(SaveProduct::class)->handle($brand, null, $data))->toThrow(ValidationException::class);
});

it('shows the category on the product editor and the products list', function (): void {
    [$operator, $admin] = productCategoryConsole();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'pc-editor']);
    $category = ProductCategory::factory()->create(['brand_id' => $brand->getKey(), 'name' => 'Drinks', 'slug' => 'drinks']);
    $product = productOf($brand, ['category_id' => $category->getKey(), 'age_restriction' => '16']);

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST."/admin/products/{$product->getKey()}/edit")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/products/Edit')
            ->where('product.categoryId', $category->getKey())
            ->where('product.ageRestriction', '16')
            ->where('categories.0.name', 'Drinks'));

    $this->actingAs($admin)
        ->get(PRODUCT_CATEGORY_HOST.'/admin/products?brand='.$brand->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.data.0.categoryName', 'Drinks'));
});
