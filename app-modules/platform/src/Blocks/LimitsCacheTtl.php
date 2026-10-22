<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

/**
 * A block type whose rendering goes stale at a known moment (a sale
 * opening). On a {@see ViewerIndependent} type,
 * `BlockCompositionRenderer::renderCached()` keeps the composition no longer
 * than the shortest `cacheTtlFor()` among its blocks; on any type, the guest
 * page cache keeps a page holding the block fresh no longer than that either
 * (`GuestPageCache::limitTtl()`). Implementing it does not make a type
 * shared between viewers — that is {@see ViewerIndependent}'s declaration
 * alone.
 */
interface LimitsCacheTtl
{
    /**
     * @param  array<string, mixed>  $data  the block's stored data
     * @return int seconds, at most $maxSeconds, at least 1
     */
    public function cacheTtlFor(array $data, int $maxSeconds): int;
}
