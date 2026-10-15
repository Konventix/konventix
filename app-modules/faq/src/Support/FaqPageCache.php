<?php

declare(strict_types=1);

namespace Konventix\Faq\Support;

use Konventix\Platform\Caching\BrandCache;

/**
 * The BrandCache scope the public help page is cached under. Every FAQ write
 * bumps it after commit, so a reader never keeps a stale page (D-FAQ-05).
 */
final class FaqPageCache
{
    public const string SCOPE = 'faq';

    public static function invalidate(string $brandId): void
    {
        app(BrandCache::class)->bumpScopeAfterCommit($brandId, self::SCOPE);
    }
}
