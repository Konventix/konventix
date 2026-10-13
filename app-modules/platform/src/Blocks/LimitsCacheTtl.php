<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

/**
 * A viewer-independent block type whose rendering goes stale at a known
 * moment (a sale opening): `BlockCompositionRenderer::renderCached()` keeps
 * the composition no longer than the shortest `cacheTtlFor()` among its blocks.
 */
interface LimitsCacheTtl
{
    /**
     * @param  array<string, mixed>  $data  the block's stored data
     * @return int seconds, at most $maxSeconds, at least 1
     */
    public function cacheTtlFor(array $data, int $maxSeconds): int;
}
