<?php

declare(strict_types=1);

namespace Konventix\Agenda\Programme;

use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Caching\BrandCache;

/**
 * The one observer of everything the cached public programme is built from
 * (0.24.2): bumps `programme:{eventId}` after commit. A save that changed
 * nothing bumps nothing; a row that moved events evicts the old one too.
 */
final class InvalidateProgramme
{
    /** An insert never syncs changes: creation is its own event. */
    public function created(Model $model): void
    {
        $this->bump($model);
    }

    public function saved(Model $model): void
    {
        if (! $model->wasChanged()) {
            return;
        }

        $this->bump($model);
    }

    public function deleted(Model $model): void
    {
        $this->bump($model);
    }

    private function bump(Model $model): void
    {
        $brandId = (string) $model->getAttribute('brand_id');
        $cache = app(BrandCache::class);

        foreach (array_unique([$model->getAttribute('event_id'), $model->getOriginal('event_id')]) as $eventId) {
            if (is_string($eventId) && $eventId !== '') {
                $cache->bumpScopeAfterCommit($brandId, 'programme:'.$eventId);
            }
        }
    }
}
