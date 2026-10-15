<?php

declare(strict_types=1);

namespace Konventix\Faq\Actions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The shared half of the two reorder Actions: the submitted list must be
 * exactly the current rows (checked under a row lock, so a row created or
 * deleted meanwhile is refused rather than silently dropped), then positions
 * are written 0..n-1.
 */
trait ReordersFaqRows
{
    /**
     * @param  Builder<*>  $rows  already limited to the list being ordered
     * @param  list<string>  $orderedIds
     */
    private function applyOrder(Builder $rows, array $orderedIds): void
    {
        $current = $rows->clone()->lockForUpdate()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();

        if (count($orderedIds) !== count(array_unique($orderedIds))
            || array_diff($current, $orderedIds) !== []
            || array_diff($orderedIds, $current) !== []) {
            throw ValidationException::withMessages(['ids' => __('The list changed meanwhile. Reload the page and try again.')]);
        }

        foreach ($orderedIds as $position => $id) {
            $rows->clone()->whereKey($id)->update(['position' => $position]);
        }
    }
}
