<?php

declare(strict_types=1);

namespace Konventix\Platform\Branding;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\BrandIdentityData;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * Turns whoever the request resolved to into the identity the shell renders.
 *
 * A brand's identity is three media lookups, so it is cached per brand in
 * `BrandCache` (0.24.0 §4a) as a plain array, and memoized per instance on
 * top so the two readers of one request (ResolveBrand, the shared props) ask
 * the cache once. A media URL depends on the brand's storage settings
 * (ADR-0043 point 6) and, for proxied delivery, on the URL root the request
 * came in on — so the key carries the root, and a write to the brand, its
 * storage settings or a media item it wears bumps the brand's version
 * (`InvalidateBrandCache`). The binding is scoped, so the memo dies with the
 * request even on a long-lived Octane worker. The memo is keyed by the
 * brand's cache version too, like `BrandOperatorPreferences`: a request that
 * edits the brand and then renders (the console's own save) sees the edit,
 * because the bump moves this request's version.
 */
final class BrandIdentityResolver
{
    /** @var array<string, BrandIdentityData> by `{brand id}:{brand cache version}` */
    private array $memo = [];

    public function __construct(
        private readonly MediaLibrary $library,
        private readonly BrandCache $cache,
    ) {}

    public function forBrand(Brand $brand): BrandIdentityData
    {
        $brandId = (string) $brand->getKey();
        $memoKey = $brandId.':'.$this->cache->version($brandId);

        if (isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        /** @var array{name: string, logoUrl: string|null, logoDarkUrl: string|null, logoAlt: string|null, faviconUrl: string|null} $identity */
        $identity = $this->cache->remember($brandId, 'identity@'.url('/'), fn (): array => $this->resolve($brand));

        return $this->memo[$memoKey] = new BrandIdentityData(...$identity);
    }

    /**
     * @return array{name: string, logoUrl: string|null, logoDarkUrl: string|null, logoAlt: string|null, faviconUrl: string|null}
     */
    private function resolve(Brand $brand): array
    {
        // One call for the light mark, because a renderer needs its URL and
        // its alt text together and MediaLibrary::referenceFor exists to
        // spare the second lookup.
        $logo = $brand->logo_media_id === null
            ? null
            : $this->library->referenceFor($brand->logo_media_id);

        return [
            'name' => $brand->name,
            'logoUrl' => $logo['url'] ?? null,
            'logoDarkUrl' => $this->urlFor($brand->logo_dark_media_id),
            'logoAlt' => $logo['altText'] ?? null,
            'faviconUrl' => $this->urlFor($brand->favicon_media_id),
        ];
    }

    /**
     * The operator console's identity (ADR-0029). No assets: media is
     * brand-owned and the admin host resolves no brand, so the console
     * always wears the bundled mark and says whose console it is.
     */
    public function forOperator(Operator $operator): BrandIdentityData
    {
        return new BrandIdentityData(
            name: $operator->name,
            logoUrl: null,
            logoDarkUrl: null,
            logoAlt: null,
            faviconUrl: null,
        );
    }

    /**
     * What the shell wears when nothing is resolved at all — the entrance
     * client, error pages rendered before middleware, tests.
     */
    public function fallback(): BrandIdentityData
    {
        return new BrandIdentityData(
            name: (string) config('app.name', 'Konventix'),
            logoUrl: null,
            logoDarkUrl: null,
            logoAlt: null,
            faviconUrl: null,
        );
    }

    private function urlFor(?string $mediaId): ?string
    {
        return $mediaId === null ? null : $this->library->urlFor($mediaId);
    }
}
