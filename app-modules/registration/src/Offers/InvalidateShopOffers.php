<?php

declare(strict_types=1);

namespace Konventix\Registration\Offers;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Registration\Models\EntryCondition;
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
    public function created(RegistrationType|EventSummary|EntryCondition $model): void
    {
        $this->bump($model);
    }

    public function saved(RegistrationType|EventSummary|EntryCondition $model): void
    {
        if (! $model->wasChanged()) {
            return;
        }

        $this->bump($model);
    }

    public function deleted(RegistrationType|EventSummary|EntryCondition $model): void
    {
        $this->bump($model);
    }

    private function bump(RegistrationType|EventSummary|EntryCondition $model): void
    {
        $brandId = (string) $model->brand_id;
        $cache = app(BrandCache::class);

        if (! $model instanceof EntryCondition) {
            $cache->bumpScopeAfterCommit($brandId, 'shop');
        }

        if ($model instanceof EventSummary) {
            return;
        }

        // The registration form (0.24.2 A4) lives in `event:{id}`. A type
        // that moved events evicts the old one too; an entry condition
        // evicts every event whose types use it.
        $eventIds = [$model->getAttribute('event_id'), $model->getOriginal('event_id')];

        if ($model instanceof EntryCondition) {
            $eventIds = [...$eventIds, ...DB::table('registration_type_entry_condition')
                ->join('registration_types', 'registration_types.id', '=', 'registration_type_entry_condition.registration_type_id')
                ->where('registration_type_entry_condition.entry_condition_id', $model->getKey())
                ->pluck('registration_types.event_id')
                ->all()];
        }

        foreach (array_unique(array_filter($eventIds, static fn (mixed $id): bool => is_string($id) && $id !== '')) as $eventId) {
            $cache->bumpScopeAfterCommit($brandId, RegistrationFormCache::scopeFor($eventId));
        }
    }
}
