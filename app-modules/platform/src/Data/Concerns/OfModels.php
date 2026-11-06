<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Concerns;

/**
 * A list answer for a Data class with a one-argument `ofModel()` factory: the
 * controller hands over the rows, the class shapes each one (ADR-0009). It is
 * named `of*` on purpose: a `from*` static on a Data class is a magic creator
 * (`.ai/rules/data.md`).
 */
trait OfModels
{
    /**
     * @param  iterable<mixed>  $models
     * @return list<array<string, mixed>>
     */
    public static function ofModels(iterable $models): array
    {
        $rows = [];

        foreach ($models as $model) {
            $rows[] = static::ofModel($model)->toArray();
        }

        return $rows;
    }

    /**
     * The same list as Data objects, for a caller that hands them on typed
     * (`list<self>`) rather than as arrays.
     *
     * @param  iterable<mixed>  $models
     * @return list<self>
     */
    public static function listOfModels(iterable $models): array
    {
        $rows = [];

        foreach ($models as $model) {
            $rows[] = static::ofModel($model);
        }

        return $rows;
    }
}
