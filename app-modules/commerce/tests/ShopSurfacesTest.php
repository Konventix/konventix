<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Shop\ShopCatalogue;

/**
 * ADR-0080 point 4: the shop and the cart are there on every brand; what
 * shows is decided by content — a published product, live cart lines — and
 * a host without a brand still 404s both.
 *
 * Helper names prefixed `shopSurfaces*` — Pest helpers are process-global.
 */
function shopSurfacesNavLabels(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['nav'])->pluck('label')->all();
}

it('serves the shop and the cart on a brand that never had a shop switch', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->get('/shop')->assertOk();
    $this->actingAs($user)->get('/cart')->assertOk();
});

it('404s the shop and the cart on a host without a brand', function (): void {
    $user = User::factory()->create();

    $this->get('http://no-brand-here.test/shop')->assertNotFound();
    $this->actingAs($user)->get('http://no-brand-here.test/cart')->assertNotFound();
});

it('shows Shop only with a published product and Cart only with live lines', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(shopSurfacesNavLabels($page))
        ->not->toContain('Shop')
        ->not->toContain('Cart'));

    // A draft is not something to show.
    $draft = Product::factory()->create();
    ProductVariant::factory()->create(['product_id' => $draft->getKey()]);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(shopSurfacesNavLabels($page))->not->toContain('Shop'));

    $product = Product::factory()->published()->create();
    ProductVariant::factory()->create(['product_id' => $product->getKey()]);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => expect(shopSurfacesNavLabels($page))
        ->toContain('Shop')
        ->not->toContain('Cart'));

    // Signed in with an empty cart: still no Cart entry.
    $cart = app(OpenCart::class)->handle($brand->getKey(), $user->getKey());

    $this->actingAs($user)->get('/')->assertInertia(fn (AssertableInertia $page) => expect(shopSurfacesNavLabels($page))->not->toContain('Cart'));

    CartLine::factory()->forCart($cart)->registration()->create();

    $this->actingAs($user)->get('/')->assertInertia(fn (AssertableInertia $page) => expect(shopSurfacesNavLabels($page))->toContain('Cart'));
});

it('answers ShopCatalogue from published products of that brand only', function (): void {
    $brand = $this->withBrand();
    $catalogue = app(ShopCatalogue::class);

    expect($catalogue->hasPublishedProducts($brand->getKey()))->toBeFalse();

    Product::factory()->published()->create();

    expect($catalogue->hasPublishedProducts($brand->getKey()))->toBeTrue()
        ->and($catalogue->hasPublishedProducts((string) Str::ulid()))->toBeFalse();
});

it('flips the cached Shop entry on the next request when the only product is unpublished, republished or deleted', function (): void {
    // 0.24.0 §4a: the "any published product?" answer is cached per brand;
    // a publish-state change bumps the brand, so nobody waits for the TTL.
    $this->withBrand();
    $product = Product::factory()->published()->create();
    ProductVariant::factory()->create(['product_id' => $product->getKey()]);

    $navOnNextRequest = function (): array {
        $this->app->forgetScopedInstances();
        $labels = [];
        $this->get('/')->assertInertia(function (AssertableInertia $page) use (&$labels): void {
            $labels = shopSurfacesNavLabels($page);
        });

        return $labels;
    };

    expect($navOnNextRequest())->toContain('Shop');

    $product->refresh()->forceFill(['published_at' => null])->save();
    expect($navOnNextRequest())->not->toContain('Shop');

    $product->refresh()->forceFill(['published_at' => now()])->save();
    expect($navOnNextRequest())->toContain('Shop');

    $product->refresh()->delete();
    expect($navOnNextRequest())->not->toContain('Shop');
});

it('leaves the brand cache alone for a product write that does not touch its publish state', function (): void {
    $brand = $this->withBrand();
    $product = Product::factory()->published()->create();
    $cache = app(BrandCache::class);
    $version = $cache->version($brand->getKey());

    $product->refresh()->forceFill(['name' => 'Renamed shirt'])->save();

    expect($cache->version($brand->getKey()))->toBe($version);
});

it('shows a product scheduled for later once its moment comes, without a write', function (): void {
    $brand = $this->withBrand();
    Product::factory()->create(['published_at' => now()->addMinutes(5)]);
    $catalogue = app(ShopCatalogue::class);

    expect($catalogue->hasPublishedProducts($brand->getKey()))->toBeFalse();

    $this->travel(6)->minutes();

    expect($catalogue->hasPublishedProducts($brand->getKey()))->toBeTrue();
});
