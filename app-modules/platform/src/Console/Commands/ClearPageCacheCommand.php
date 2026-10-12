<?php

declare(strict_types=1);

namespace Konventix\Platform\Console\Commands;

use Illuminate\Console\Command;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;

/**
 * Empties the guest page cache (spec 0.24.0 §4b) for one brand — by ULID or
 * slug — or for every brand. It bumps the brand's `BrandCache` version, which
 * every page key carries, so the per-brand data cache starts over with it;
 * nothing is deleted, the old entries age out of the evictable store. Without
 * an argument the global version (the host lookups) moves too.
 */
final class ClearPageCacheCommand extends Command
{
    protected $signature = 'page-cache:clear {brand? : The brand ULID or slug; every brand when omitted}';

    protected $description = 'Empty the guest page cache (and the per-brand data cache) for one brand or all of them';

    public function handle(BrandCache $cache): int
    {
        $wanted = $this->argument('brand');

        if (is_string($wanted) && $wanted !== '') {
            $brand = Brand::query()->whereKey($wanted)->orWhere('slug', $wanted)->first();

            if ($brand === null) {
                $this->error(sprintf('No brand with the id or slug "%s".', $wanted));

                return self::FAILURE;
            }

            $cache->bump((string) $brand->getKey());
            $this->info(sprintf('Page cache cleared for brand %s.', $brand->slug));

            return self::SUCCESS;
        }

        $count = 0;

        Brand::query()->orderBy('id')->each(function (Brand $brand) use ($cache, &$count): void {
            $cache->bump((string) $brand->getKey());
            $count++;
        });

        $cache->bumpGlobal();
        $this->info(sprintf('Page cache cleared for %d brand(s).', $count));

        return self::SUCCESS;
    }
}
