<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

use Closure;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\CachedRows;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The host lookup `ResolveBrand` does on every request, extracted so the
 * error-page locale hook (`bootstrap/app.php`) can run the same lookup for a
 * request that never reached the middleware stack — an unknown route 404s in
 * the router before `ResolveBrand` gets a chance to run (#338, #325).
 *
 * Which id a host belongs to is cached under `BrandCache`'s global version
 * (0.24.0 §4a), so a warm request pays no database read: the model rows
 * come from `CachedRows` too. A brand-domain, brand or
 * operator `admin_host` write bumps that version (`InvalidateBrandCache`).
 * The cached value is `['id' => ?string]` — never the model, and never a
 * bare `null`, which the cache would not keep.
 *
 * A miss is cached too, but only for `MISS_TTL_SECONDS`: the Host header is
 * the client's to choose and nothing in the application bounds it (no
 * `TrustHosts` — every brand domain is a valid host, ADR-0001), so a scan
 * of made-up hosts would otherwise fill the evictable instance with ten-
 * minute entries and push out the ones every real request needs.
 */
final class BrandHostResolver
{
    private const int MISS_TTL_SECONDS = 30;

    private const int HIT_TTL_SECONDS = 600;

    public function __construct(
        private readonly BrandCache $cache,
        private readonly CachedRows $rows,
    ) {}

    public function operatorForHost(string $host): ?Operator
    {
        $id = $this->idFor("host:operator:{$host}", fn (): ?string => Operator::query()->where('admin_host', $host)->value('id'));

        return $id === null ? null : $this->rows->operator($id);
    }

    public function operatorForApiHost(string $host): ?Operator
    {
        return Operator::query()->where('api_host', $host)->first();
    }

    /**
     * D-MCP-06: the operator whose MCP host this is. Only the host decides —
     * the switch is checked by the MCP middleware, so a switched-off host
     * answers its clear "MCP is off" error instead of a bare 404.
     */
    public function operatorForMcpHost(string $host): ?Operator
    {
        return Operator::query()->where('mcp_host', $host)->first();
    }

    public function brandForHost(string $host): ?Brand
    {
        $id = $this->idFor("host:brand:{$host}", fn (): ?string => Brand::query()
            ->whereHas('domains', fn ($query) => $query->where('host', $host))
            ->value('id'));

        return $id === null ? null : $this->rows->brand($id);
    }

    /**
     * @param  Closure(): ?string  $lookup
     */
    private function idFor(string $key, Closure $lookup): ?string
    {
        /** @var array{id: string|null} $cached */
        $cached = $this->cache->rememberGlobal(
            $key,
            fn (): array => ['id' => $lookup()],
            static fn (array $value): int => $value['id'] === null ? self::MISS_TTL_SECONDS : self::HIT_TTL_SECONDS,
        );

        return $cached['id'];
    }
}
