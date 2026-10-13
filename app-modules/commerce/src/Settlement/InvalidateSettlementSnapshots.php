<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Caching\BrandCache;

/**
 * Moves the brand's `settlement` scope after a settlement account write
 * (0.24.2 A5), except writes that touch only columns the cache does not hold.
 */
final class InvalidateSettlementSnapshots
{
    private const array NOT_CACHED = ['capabilities', 'capabilities_checked_at', 'provider_account_id', 'credentials', 'updated_at'];

    /**
     * An insert never syncs changes (`getChanges()` stays empty in `saved`),
     * so creation is its own event.
     */
    public function created(SettlementAccount $account): void
    {
        $this->invalidate($account);
    }

    public function saved(SettlementAccount $account): void
    {
        $changes = $account->getChanges();

        if ($changes === [] || array_diff(array_keys($changes), self::NOT_CACHED) === []) {
            return;
        }

        $this->invalidate($account);
    }

    public function deleted(SettlementAccount $account): void
    {
        $this->invalidate($account);
    }

    private function invalidate(SettlementAccount $account): void
    {
        $brandId = (string) $account->brand_id;

        // This request sees its own write at once; others see the bump.
        app(SettlementAccountSnapshots::class)->forget($brandId);
        app(BrandCache::class)->bumpScopeAfterCommit($brandId, 'settlement');
    }
}
