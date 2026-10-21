<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Data\ProductVariantData;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Enums\AgeRestriction;
use Konventix\Commerce\Enums\PriceDisplay;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;

/**
 * F5a (D-COM-33): what the shop shows of the catalogue — products grouped by
 * category, the youth-protection mark on the shop, the product page and the
 * cart — and what the console saves for it. Helper names are prefixed
 * `shopCatalogue*` (Pest helpers are process-global, .ai/rules/tests.md).
 */
beforeEach(function (): void {
    config([
        'cache.stores.shop-catalogue-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'shop-catalogue-test',
    ]);
    app()->forgetScopedInstances();
});

function shopCatalogueProduct(string $name, ?ProductCategory $category = null, array $attributes = []): Product
{
    $product = Product::factory()->published()->create(array_merge([
        'name' => $name,
        'category_id' => $category?->getKey(),
    ], $attributes));

    ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();

    return $product;
}

it('lists the products grouped by category in position order, uncategorised last', function (): void {
    $this->withBrand();
    $food = ProductCategory::factory()->atPosition(2)->create(['name' => 'Food', 'slug' => 'food', 'description' => 'Hot and cold']);
    $drinks = ProductCategory::factory()->atPosition(1)->create(['name' => 'Drinks', 'slug' => 'drinks']);

    shopCatalogueProduct('Zebra Shirt');
    shopCatalogueProduct('Pizza', $food);
    shopCatalogueProduct('Water', $drinks);
    shopCatalogueProduct('Cola', $drinks);
    shopCatalogueProduct('Apron');

    $this->get('/shop')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('shop/Index')
            ->where('products', fn ($products): bool => collect($products)->pluck('name')->all() === ['Cola', 'Water', 'Pizza', 'Apron', 'Zebra Shirt'])
            ->where('products.0.category.name', 'Drinks')
            ->where('products.2.category.name', 'Food')
            ->where('products.2.category.description', 'Hot and cold')
            ->where('products.3.category', null)
            ->where('products.4.category', null));
});

it('keeps two categories of one position apart', function (): void {
    $this->withBrand();
    $first = ProductCategory::factory()->atPosition(1)->create(['name' => 'Alpha', 'slug' => 'alpha']);
    $second = ProductCategory::factory()->atPosition(1)->create(['name' => 'Beta', 'slug' => 'beta']);

    shopCatalogueProduct('B product', $second);
    shopCatalogueProduct('A product', $first);

    $this->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products', fn ($products): bool => collect($products)->pluck('name')->all() === ['A product', 'B product']));
});

it('shows a renamed or reordered category on the next request, not after the cache expires', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $drinks = ProductCategory::factory()->atPosition(1)->create(['name' => 'Drinks', 'slug' => 'drinks']);
    $food = ProductCategory::factory()->atPosition(2)->create(['name' => 'Food', 'slug' => 'food']);
    shopCatalogueProduct('Cola', $drinks);
    shopCatalogueProduct('Pizza', $food);

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products.0.name', 'Cola')
        ->where('products.0.category.name', 'Drinks'));

    $drinks->update(['name' => 'Cold drinks', 'position' => 3]);
    app()->forgetScopedInstances();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products.0.name', 'Pizza')
        ->where('products.1.category.name', 'Cold drinks'));
});

it('ships the youth-protection mark on the shop, the product page and the cart line', function (): void {
    $brand = $this->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();
    $user = User::factory()->create();
    $beer = shopCatalogueProduct('Beer', attributes: ['age_restriction' => AgeRestriction::From16]);
    shopCatalogueProduct('Spirits', attributes: ['age_restriction' => AgeRestriction::From18]);
    shopCatalogueProduct('Water');

    $this->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products', fn ($products): bool => collect($products)->pluck('ageRestriction', 'name')->all() === [
            'Beer' => '16',
            'Spirits' => '18',
            'Water' => 'none',
        ]));

    $this->get('/shop/'.$beer->slug)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('shop/Show')
        ->where('product.ageRestriction', '16'));

    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());
    app(AddProductToCart::class)->handle($cart, $beer->variants()->firstOrFail(), 1);

    $this->actingAs($user)->get('/cart')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('cart.lines.0.ageRestriction', '16'));
});

it('answers the minimum age of each restriction', function (): void {
    expect(AgeRestriction::None->minimumAge())->toBeNull()
        ->and(AgeRestriction::From16->minimumAge())->toBe(16)
        ->and(AgeRestriction::From18->minimumAge())->toBe(18)
        ->and(AgeRestriction::None->isRestricted())->toBeFalse()
        ->and(AgeRestriction::From18->isRestricted())->toBeTrue();
});

it('defaults an existing product to no category, no age mark, no deadline and no deposit', function (): void {
    $this->withBrand();
    $product = Product::factory()->create();

    expect($product->category_id)->toBeNull()
        ->and($product->age_restriction)->toBe(AgeRestriction::None)
        ->and($product->pre_order_deadline_at)->toBeNull()
        ->and($product->deposit_gross)->toBeNull()
        ->and($product->preOrderDeadline())->toBeNull()
        ->and($product->preOrderClosed())->toBeFalse();
});

it('saves the catalogue fields of a product: category, age mark, deadline as a UTC instant, deposit', function (): void {
    $brand = $this->withBrand();
    $category = ProductCategory::factory()->create(['slug' => 'drinks']);

    $product = app(SaveProduct::class)->handle($brand, null, SaveProductData::from([
        'name' => 'Club Mate', 'slug' => 'club-mate', 'description' => null, 'eventId' => null, 'imageMediaId' => null,
        'taxClass' => 'reduced', 'unitAmountNet' => '2.00', 'priceDisplay' => 'gross', 'published' => true,
        'stockCapacity' => null,
        'variants' => [
            ['id' => null, 'label' => '0,33 l', 'sku' => null, 'unitAmountNet' => null, 'depositGross' => null, 'stockCapacity' => 100, 'position' => 0],
            ['id' => null, 'label' => 'Kasten 20×0,5 l', 'sku' => null, 'unitAmountNet' => '36.00', 'depositGross' => '3.50', 'stockCapacity' => 10, 'position' => 1],
            ['id' => null, 'label' => 'One-way', 'sku' => null, 'unitAmountNet' => null, 'depositGross' => '0.00', 'stockCapacity' => 10, 'position' => 2],
        ],
        'categoryId' => $category->getKey(),
        'ageRestriction' => '16',
        'preOrderDeadlineAt' => '2026-11-18T22:00:00+02:00',
        'depositGross' => '0.08',
    ]));

    expect($product->category_id)->toBe($category->getKey())
        ->and($product->age_restriction)->toBe(AgeRestriction::From16)
        ->and($product->pre_order_deadline_at?->utc()->toIso8601String())->toBe('2026-11-18T20:00:00+00:00')
        ->and($product->deposit_gross)->toBe('0.08');

    $variants = ProductVariant::withoutBrandScope()->where('product_id', $product->getKey())->orderBy('position')->get();

    expect($variants->pluck('label')->all())->toBe(['0,33 l', 'Kasten 20×0,5 l', 'One-way'])
        ->and($variants->pluck('deposit_gross')->all())->toBe([null, '3.50', '0.00'])
        ->and($variants->map(fn (ProductVariant $v): ?string => $v->load('product')->effectiveDepositGross())->all())->toBe(['0.08', '3.50', null]);
});

it('stores a zero deposit on a product as none and clears the deadline when it is emptied', function (): void {
    $brand = $this->withBrand();
    $product = Product::factory()->create(['deposit_gross' => '0.25', 'pre_order_deadline_at' => now()->addDay()]);
    ProductVariant::factory()->for($product, 'product')->create();

    $saved = app(SaveProduct::class)->handle($brand, $product, SaveProductData::from([
        'name' => $product->name, 'slug' => $product->slug, 'description' => null, 'eventId' => null, 'imageMediaId' => null,
        'taxClass' => 'standard', 'unitAmountNet' => '1.00', 'priceDisplay' => 'gross', 'published' => false,
        'stockCapacity' => 5, 'variants' => [], 'depositGross' => '0.00', 'preOrderDeadlineAt' => null,
    ]));

    expect($saved->deposit_gross)->toBeNull()
        ->and($saved->pre_order_deadline_at)->toBeNull();
});

it('keeps the earlier callers of SaveProductData valid without any of the new fields', function (): void {
    $brand = $this->withBrand();

    $product = app(SaveProduct::class)->handle($brand, null, new SaveProductData(
        name: 'Shirt',
        slug: 'shirt',
        description: null,
        eventId: null,
        imageMediaId: null,
        taxClass: TaxClass::Standard,
        unitAmountNet: '10.00',
        priceDisplay: PriceDisplay::Gross,
        published: false,
        stockCapacity: 3,
        variants: [new ProductVariantData(id: null, label: 'M', sku: null, unitAmountNet: null, stockCapacity: 3, position: 0)],
    ));

    expect($product->category_id)->toBeNull()
        ->and($product->age_restriction)->toBe(AgeRestriction::None)
        ->and($product->deposit_gross)->toBeNull();
});
