<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Konventix\Compliance\Models\Policy;
use Konventix\Platform\Caching\BrandCache;

/**
 * Where the cookie dialog's "Read the privacy policy" link goes: the
 * brand's readable privacy policy, or null when the brand has none to show
 * (no brand at all, as on the admin host, or no published, effective
 * version), so the dialog renders no link rather than one that answers 404.
 * Cached for a minute per brand: publishing a first privacy policy shows
 * the link within that minute.
 */
final readonly class PrivacyPolicyLink
{
    private const int TTL_SECONDS = 60;

    public function __construct(private BrandCache $cache) {}

    public function forBrand(?string $brandId): ?string
    {
        if ($brandId === null) {
            return null;
        }

        /** @var array{url: string|null} $cached */
        $cached = $this->cache->remember(
            $brandId,
            'privacy-url',
            fn (): array => ['url' => $this->resolve($brandId)],
            self::TTL_SECONDS,
        );

        return $cached['url'];
    }

    private function resolve(string $brandId): ?string
    {
        $policy = Policy::resolveFor($brandId, 'privacy');

        if ($policy === null || $policy->currentVersion() === null) {
            return null;
        }

        return route('policies.show', ['slug' => 'privacy'], absolute: false);
    }
}
