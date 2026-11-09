<?php

declare(strict_types=1);

namespace Konventix\Compliance\Retention;

use Konventix\Compliance\Events\RetentionPeriodElapsed;

/**
 * The dry-run half of a retention listener (#699): how many rows it would
 * delete or scrub for a signal, without doing it.
 *
 * Implemented by the module that owns the data, on the same class that acts
 * on the signal and through the same query, so the report and the deletion
 * cannot disagree about what is "out of retention". Counts only: a report an
 * operator reads before switching a rule on must never name a person.
 */
interface CountsRetention
{
    /**
     * @return array<string, int> brand id => rows the signal would remove
     */
    public function countFor(RetentionPeriodElapsed $event): array;
}
