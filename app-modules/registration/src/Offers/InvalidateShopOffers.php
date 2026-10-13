<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;

/**
 * The one observer of a registration type (and of the event summary the
 * offers are listed through): bumps the brand's `shop` scope when the
 * `shop.index` slot's offers can change. A save that changed nothing bumps
 * nothing. The scope name is a plain string shared with Commerce's
 * `ShopProductCache::SCOPE`; this module imports nothing from it (ADR-0004).
 *
 * Other cached views of a type (the landing page, the tickets block) extend
 * this class rather than adding an observer. A summary written through the
 * query builder (`ProjectEventSummary`) fires no model event and bumps by
 * hand.
 */
final class InvalidateShopOffers
{
    /** An insert never syncs changes, and `wasRecentlyCreated` outlives it: creation is its own event. */
    public function created(RegistrationType|EventSummary $model): void
    {
        $this->bump((string) $model->brand_id);
    }

    public function saved(RegistrationType|EventSummary $model): void
    {
        if (! $model->wasChanged()) {
            return;
        }

        $this->bump((string) $model->brand_id);
    }

    public function deleted(RegistrationType|EventSummary $model): void
    {
        $this->bump((string) $model->brand_id);
    }

    private function bump(string $brandId): void
    {
        app(BrandCache::class)->bumpScopeAfterCommit($brandId, 'shop');
    }
}
