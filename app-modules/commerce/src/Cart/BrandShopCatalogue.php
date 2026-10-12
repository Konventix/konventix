<?php

declare(strict_types=1);

namespace Konventix\Commerce\Cart;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Models\Product;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Shop\ShopCatalogue;

/**
 * Commerce's answer to Platform's `ShopCatalogue` (ADR-0080): a brand's
 * shop has something in it once it has a published product. Explicit brand,
 * no ambient scope — the welcome mail asks from a queued listener, where no
 * host resolved a brand (ADR-0010). Stateless, safe under Octane.
 *
 * The "Shop" nav entry asks on every brand-host request, so the answer is
 * cached per brand in Platform's `BrandCache` (0.24.0 spec §4a).
 * `InvalidateShopVisibility` bumps the brand when a product's publish
 * state changes; a product published for a moment still to come is the one
 * change no write announces, so a "nothing yet" answer lives only until then.
 */
final class BrandShopCatalogue implements ShopCatalogue
{
    private const int TTL_SECONDS = 600;

    public function hasPublishedProducts(string $brandId): bool
    {
        /** @var array{visible: bool, ttl: int} $answer */
        $answer = app(BrandCache::class)->remember(
            $brandId,
            'shop-has-published-products',
            fn (): array => $this->answer($brandId),
            static fn (array $answer): int => $answer['ttl'],
        );

        return $answer['visible'];
    }

    /**
     * @return array{visible: bool, ttl: int}
     */
    private function answer(string $brandId): array
    {
        $visible = Product::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->published()
            ->exists();

        if ($visible) {
            return ['visible' => true, 'ttl' => self::TTL_SECONDS];
        }

        $next = Product::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('published_at', '>', now())
            ->min('published_at');

        $ttl = $next === null
            ? self::TTL_SECONDS
            : (int) max(1, min(self::TTL_SECONDS, ceil(CarbonImmutable::now()->diffInSeconds(CarbonImmutable::parse((string) $next)))));

        return ['visible' => false, 'ttl' => $ttl];
    }
}
