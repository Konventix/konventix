<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Cart\ProductPageUrls;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Operator;
use Laravel\Pennant\Feature;

/**
 * A2 (spec 0.24.2): guest page cache for /shop and /shop/{slug} when the
 * waiting-room gate admits anyone, the product DTO cache for everyone else,
 * stock always live. Helper names prefixed `shopCache*` (tests.md).
 */
beforeEach(function (): void {
    config([
        'cache.stores.shop-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'shop-cache-test',
        'platform.page_cache.enabled' => true,
    ]);
    app()->forgetScopedInstances();
});

/** The request boundary FPM and Octane give (tests.md). */
function shopCacheNextRequest(): void
{
    app()->forgetScopedInstances();
    Feature::flushCache();
}

/**
 * @param  list<string>  $queries
 */
function shopCacheCount(array $queries, string $table): int
{
    return count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"'.$table.'"')));
}

it('serves the second guest request of /shop from the page cache when the waiting room is off', function (): void {
    $this->withBrand();
    $product = Product::factory()->published()->create(['name' => 'Cached Shirt']);
    ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();

    $this->get('/shop')->assertOk()->assertHeader('X-Page-Cache', 'miss')->assertSee('Cached Shirt');

    shopCacheNextRequest();
    $queries = queryBudgetQueries(fn () => $this->get('/shop')->assertOk()->assertHeader('X-Page-Cache', 'hit')->assertSee('Cached Shirt'));

    // The brand row and the waiting-room feature lookup; nothing of the shop.
    expect(count($queries))->toBeLessThanOrEqual(3, implode("\n", $queries))
        ->and(shopCacheCount($queries, 'products'))->toBe(0)
        ->and(shopCacheCount($queries, 'product_variants'))->toBe(0);
});

it('caches the product page too, and never a 404', function (): void {
    $this->withBrand();
    $product = Product::factory()->published()->create(['slug' => 'cached-mug']);
    ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();

    $this->get('/shop/cached-mug')->assertOk()->assertHeader('X-Page-Cache', 'miss');
    shopCacheNextRequest();
    $this->get('/shop/cached-mug')->assertOk()->assertHeader('X-Page-Cache', 'hit');

    $this->get('/shop/nothing-here')->assertNotFound()->assertHeaderMissing('X-Page-Cache');
    shopCacheNextRequest();
    $this->get('/shop/nothing-here')->assertNotFound()->assertHeaderMissing('X-Page-Cache');
});

it('never serves or stores the page cache for a brand whose waiting room is on', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $product = Product::factory()->published()->create();
    ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();

    $this->get('/shop')->assertRedirect()->assertHeaderMissing('X-Page-Cache');
    shopCacheNextRequest();
    $this->get('/shop')->assertRedirect()->assertHeaderMissing('X-Page-Cache');
});

it('stops serving a cached page the moment the waiting room is switched on', function (): void {
    $brand = $this->withBrand();
    $product = Product::factory()->published()->create();
    ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();

    $this->get('/shop')->assertHeader('X-Page-Cache', 'miss');
    shopCacheNextRequest();
    $this->get('/shop')->assertHeader('X-Page-Cache', 'hit');

    $this->activateFeature('commerce:waiting-room', $brand);
    shopCacheNextRequest();

    $this->get('/shop')->assertRedirect()->assertHeaderMissing('X-Page-Cache');
});

it('shows a product edit on the next guest request', function (): void {
    $this->withBrand();
    $product = Product::factory()->published()->create(['name' => 'Old Name']);
    ProductVariant::factory()->for($product, 'product')->withCapacity(5)->create();

    $this->get('/shop')->assertSee('Old Name');
    shopCacheNextRequest();

    $product->update(['name' => 'New Name']);
    shopCacheNextRequest();

    $this->get('/shop')->assertHeader('X-Page-Cache', 'miss')->assertSee('New Name')->assertDontSee('Old Name');
});

it('serves the signed-in shop index from the product cache and reads stock live', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $product = Product::factory()->published()->create();
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(2)->create();

    $this->actingAs($user)->get('/shop')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products.0.soldOut', false)
        ->where('products.0.variants.0.remaining', 2));

    // A sale: one conditional stock write, which must not bump the scope.
    $variant->consumeStock(2);

    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/shop')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('products.0.soldOut', true)
        ->where('products.0.variants.0.remaining', 0)));

    expect(shopCacheCount($queries, 'products'))->toBe(0)
        ->and(shopCacheCount($queries, 'media_items'))->toBe(0)
        // The one live read: remaining stock of the listed products.
        ->and(shopCacheCount($queries, 'product_variants'))->toBe(1);
});

it('drops the cached products on a variant or product write', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $product = Product::factory()->published()->create(['name' => 'Shirt']);
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(2)->create(['label' => 'M']);

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->where('products.0.variants.0.label', 'M'));

    $variant->update(['label' => 'XL']);
    shopCacheNextRequest();
    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->where('products.0.variants.0.label', 'XL'));

    $product->update(['published_at' => null]);
    shopCacheNextRequest();
    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->has('products', 0));
});

it('re-prices the cached products when the operator switches to the small-business scheme', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $product = Product::factory()->published()->create();
    ProductVariant::factory()->for($product, 'product')->withCapacity(2)->create();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->where('products.0.smallBusinessScheme', false));

    Operator::query()->findOrFail($brand->operator_id)->update(['small_business_scheme' => true]);
    shopCacheNextRequest();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->where('products.0.smallBusinessScheme', true));
});

it('answers product page links from a cached slug map and drops a product once unpublished', function (): void {
    $this->withBrand();
    $product = Product::factory()->published()->create(['slug' => 'linked-cap']);
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(2)->create();

    expect(app(ProductPageUrls::class)->forVariantIds([$variant->getKey()]))->toBe([$variant->getKey() => '/shop/linked-cap']);

    shopCacheNextRequest();
    // queryBudgetQueries() forgets the scoped BrandContext, and no HTTP request restores it here.
    $queries = queryBudgetQueries(function () use ($variant): void {
        $this->withBrand();
        expect(app(ProductPageUrls::class)->forVariantIds([$variant->getKey()]))->toBe([$variant->getKey() => '/shop/linked-cap']);
    });
    expect(shopCacheCount($queries, 'products'))->toBe(0)->and(shopCacheCount($queries, 'product_variants'))->toBe(0);

    $product->update(['published_at' => null]);
    shopCacheNextRequest();
    // The scoped BrandContext went with the request; no HTTP request restores it here.
    $this->withBrand();

    expect(app(ProductPageUrls::class)->forVariantIds([$variant->getKey()]))->toBe([]);
});

it('lists a newly created product and a variant added to a cached product on the next request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $product = Product::factory()->published()->create(['name' => 'First']);
    ProductVariant::factory()->for($product, 'product')->withCapacity(2)->create();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->has('products', 1)->has('products.0.variants', 1));

    $second = Product::factory()->published()->create(['name' => 'Second', 'slug' => 'second-new']);
    $newVariant = ProductVariant::factory()->for($second, 'product')->withCapacity(1)->create();
    ProductVariant::factory()->for($product, 'product')->withCapacity(3)->create();
    shopCacheNextRequest();
    $this->withBrand();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => $page->has('products', 2)->has('products.0.variants', 2));
    expect(app(ProductPageUrls::class)->forVariantIds([$newVariant->getKey()]))->toBe([$newVariant->getKey() => '/shop/second-new']);
});
