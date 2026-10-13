<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Illuminate\Database\Eloquent\Model;

/**
 * Observer for any brand-owned model that feeds a console list (Event).
 * `created` always bumps (a new row reports no changes inside `saved`);
 * `saved` skips a save that changed nothing.
 */
final class BumpsConsoleShellOnWrite
{
    public function created(Model $model): void
    {
        $this->bump($model);
    }

    public function saved(Model $model): void
    {
        if ($model->wasChanged()) {
            $this->bump($model);
        }
    }

    public function deleted(Model $model): void
    {
        $this->bump($model);
    }

    private function bump(Model $model): void
    {
        foreach ([$model->getAttribute('brand_id'), $model->getOriginal('brand_id')] as $brandId) {
            if (is_string($brandId) && $brandId !== '') {
                app(ConsoleShellCache::class)->bumpForBrand($brandId);
            }
        }
    }
}
