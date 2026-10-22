<?php

declare(strict_types=1);

namespace Konventix\Commerce\Cart;

use Carbon\CarbonImmutable;
use Closure;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Caching\BrandCache;

/**
 * The shop's cross-request cache (0.24.2 A2), in the brand's `shop` scope.
 * Product DTOs and the variant → slug map are cached as plain arrays;
 * remaining stock and the sold-out flag are never cached (principle 5):
 * {@see withLiveStock()} reads them for every response. A product published
 * for a moment still to come is the one change no write announces, so every
 * entry lives at most until then ({@see ttlUntilNextPublication()}).
 * Bumped by `InvalidateShopCatalogue`; a brand bump drops it too.
 */
final class ShopProductCache
{
    public const string SCOPE = 'shop';

    private const int TTL_SECONDS = 600;

    /**
     * @param  Closure(): list<array<string, mixed>>  $build  ShopProductData arrays
     * @return list<array<string, mixed>>
     */
    public function index(string $brandId, Closure $build): array
    {
        /** @var array{products: list<array<string, mixed>>, ttl: int} $entry */
        $entry = app(BrandCache::class)->rememberIn(
            $brandId,
            self::SCOPE,
            'index:'.app()->getLocale(),
            fn (): array => ['products' => $build(), 'ttl' => $this->ttlUntilNextPublication($brandId)],
            static fn (array $entry): int => $entry['ttl'],
        );

        return $entry['products'];
    }

    /**
     * @param  Closure(): ?array<string, mixed>  $build  null for a slug that is not a published product (never stored)
     * @return array<string, mixed>|null
     */
    public function product(string $brandId, string $slug, Closure $build): ?array
    {
        /** @var array{product: array<string, mixed>, ttl: int}|null $entry */
        $entry = app(BrandCache::class)->rememberIn(
            $brandId,
            self::SCOPE,
            'product:'.sha1($slug).':'.app()->getLocale(),
            function () use ($build, $brandId): ?array {
                $product = $build();

                return $product === null ? null : ['product' => $product, 'ttl' => $this->ttlUntilNextPublication($brandId)];
            },
            static fn (?array $entry): int => $entry['ttl'] ?? self::TTL_SECONDS,
        );

        return $entry['product'] ?? null;
    }

    /**
     * Variant id → slug of its published product.
     *
     * @return array<string, string>
     */
    public function slugMap(string $brandId): array
    {
        /** @var array{map: array<string, string>, ttl: int} $entry */
        $entry = app(BrandCache::class)->rememberIn(
            $brandId,
            self::SCOPE,
            'slug-map',
            fn (): array => [
                'map' => ProductVariant::query()
                    ->join('products', 'products.id', '=', 'product_variants.product_id')
                    ->whereNotNull('products.published_at')
                    ->where('products.published_at', '<=', now())
                    ->pluck('products.slug', 'product_variants.id')
                    ->map(static fn (mixed $slug): string => (string) $slug)
                    ->all(),
                'ttl' => $this->ttlUntilNextPublication($brandId),
            ],
            static fn (array $entry): int => $entry['ttl'],
        );

        return $entry['map'];
    }

    /**
     * Overwrites `soldOut` and every variant's `remaining` from one read of
     * the stock columns, and `preOrderClosed` from the cached deadline
     * against the clock (D-COM-33: a deadline passes without any write, so
     * the flag is never cached). The database stays the arbiter at
     * add-to-cart; this is display only.
     *
     * @param  list<array<string, mixed>>  $products
     * @return list<array<string, mixed>>
     */
    public function withLiveStock(array $products): array
    {
        if ($products === []) {
            return [];
        }

        $remaining = ProductVariant::query()
            ->whereIn('product_id', array_column($products, 'id'))
            ->get(['id', 'stock_capacity', 'stock_consumed'])
            ->mapWithKeys(static fn (ProductVariant $variant): array => [(string) $variant->getKey() => $variant->remaining()]);

        return array_map(static function (array $product) use ($remaining): array {
            $variants = array_map(
                static fn (array $variant): array => [...$variant, 'remaining' => (int) $remaining->get($variant['id'], 0)],
                $product['variants'],
            );

            $product['variants'] = $variants;
            $product['soldOut'] = collect($variants)->every(static fn (array $variant): bool => $variant['remaining'] === 0);
            $deadline = $product['preOrderDeadlineAt'] ?? null;
            $product['preOrderClosed'] = is_string($deadline) && now()->greaterThanOrEqualTo(CarbonImmutable::parse($deadline));

            return $product;
        }, $products);
    }

    public function ttlUntilNextPublication(string $brandId): int
    {
        $next = Product::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('published_at', '>', now())
            ->min('published_at');

        if ($next === null) {
            return self::TTL_SECONDS;
        }

        return (int) max(1, min(self::TTL_SECONDS, ceil(CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse((string) $next)))));
    }

    /** After the outermost commit (principle 3). */
    public static function bumpAfterCommit(string $brandId): void
    {
        app(BrandCache::class)->bumpScopeAfterCommit($brandId, self::SCOPE);
    }
}
