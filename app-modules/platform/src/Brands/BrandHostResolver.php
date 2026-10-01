<?php

declare(strict_types=1);

namespace Konventix\Platform\Brands;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The host lookup `ResolveBrand` does on every request, extracted so the
 * error-page locale hook (`bootstrap/app.php`) can run the same lookup for a
 * request that never reached the middleware stack — an unknown route 404s in
 * the router before `ResolveBrand` gets a chance to run (#338, #325).
 */
final class BrandHostResolver
{
    public function operatorForHost(string $host): ?Operator
    {
        return Operator::query()->where('admin_host', $host)->first();
    }

    public function operatorForApiHost(string $host): ?Operator
    {
        return Operator::query()->where('api_host', $host)->first();
    }

    public function isApiHost(string $host): bool
    {
        return Operator::query()->where('api_host', $host)->exists();
    }

    public function brandForHost(string $host): ?Brand
    {
        return Brand::query()
            ->whereHas('domains', fn ($query) => $query->where('host', $host))
            ->first();
    }
}
