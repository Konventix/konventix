<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

use Closure;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The host lookup `ResolveBrand` does on every request, extracted so the
 * error-page locale hook (`bootstrap/app.php`) can run the same lookup for a
 * request that never reached the middleware stack — an unknown route 404s in
 * the router before `ResolveBrand` gets a chance to run (#338, #325).
 *
 * Which id a host belongs to is cached under `BrandCache`'s global version
 * (0.24.0 §4a), so a warm request pays one primary-key read for the model
 * and nothing for the miss on the other side. A brand-domain, brand or
 * operator `admin_host` write bumps that version (`InvalidateBrandCache`).
 * The cached value is `['id' => ?string]` — never the model, and never a
 * bare `null`, which the cache would not keep.
 */
final class BrandHostResolver
{
    public function __construct(private readonly BrandCache $cache) {}

    public function operatorForHost(string $host): ?Operator
    {
        $id = $this->idFor("host:operator:{$host}", fn (): ?string => Operator::query()->where('admin_host', $host)->value('id'));

        return $id === null ? null : Operator::query()->find($id);
    }

    public function operatorForApiHost(string $host): ?Operator
    {
        return Operator::query()->where('api_host', $host)->first();
    }

    public function brandForHost(string $host): ?Brand
    {
        $id = $this->idFor("host:brand:{$host}", fn (): ?string => Brand::query()
            ->whereHas('domains', fn ($query) => $query->where('host', $host))
            ->value('id'));

        return $id === null ? null : Brand::query()->find($id);
    }

    /**
     * @param  Closure(): ?string  $lookup
     */
    private function idFor(string $key, Closure $lookup): ?string
    {
        /** @var array{id: string|null} $cached */
        $cached = $this->cache->rememberGlobal($key, fn (): array => ['id' => $lookup()]);

        return $cached['id'];
    }
}
