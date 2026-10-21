<?php

declare(strict_types=1);

namespace Konventix\Resources\Observers;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceType;

/**
 * Drops the public seat plan's cached answer when what it is built from
 * changes (D-RES-07): a plan saved, published, withdrawn or deleted, and a
 * category renamed, recoloured or removed. The answer lives in the event's
 * `seating:{event}` scope of `BrandCache`, so one scope bump after commit
 * evicts the plan, its occupancy and the picker's shared map together — the
 * last two are three seconds fresh anyway.
 *
 * An observer rather than a line in each Action, for the reason Registration's
 * `InvalidateShopOffers` is one: `SavePlan`, `PublishPlan`, `UnpublishPlan`,
 * `ImportPlan`, the venue change and the category Actions all end in a model
 * `save()`, and a writer that forgot the bump would serve a withdrawn plan
 * for the TTL. Registered by `ResourcesServiceProvider` for both models.
 * The listing state of the event is the other input and is bumped by
 * `Listeners\ProjectEventWindow`, whose writes are query-builder updates.
 */
final class InvalidatePublicSeatplan
{
    public function saved(Plan|ResourceType $model): void
    {
        $this->bump($model);
    }

    public function deleted(Plan|ResourceType $model): void
    {
        $this->bump($model);
    }

    private function bump(Plan|ResourceType $model): void
    {
        app(BrandCache::class)->bumpScopeAfterCommit($model->brand_id, 'seating:'.$model->event_id);
    }
}
