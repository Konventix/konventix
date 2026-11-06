<?php

declare(strict_types=1);

namespace Konventix\Platform\Observability;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * For a metric recorder that listens to an event fired inside a money or door
 * transaction (#718): the counter is written once the transaction has
 * committed, and a failure while writing it is reported and swallowed.
 *
 * Both halves matter. `Metrics` already contains a storage failure, but a
 * recorder also resolves the brand slug through the cache store
 * (`BrandSlugs`), which can throw on a Redis blip, and inside the
 * transaction that exception rolled back a valid payment or a door scan. And
 * counting before the commit counts a payment that may be rolled back and
 * then counted again by the provider's retry.
 *
 * Outside a transaction `DB::afterCommit()` runs the closure at once, so a
 * recorder behaves exactly as before for every caller that has none.
 */
trait RecordsAfterCommit
{
    /**
     * @param  Closure(): void  $record
     */
    private function recordAfterCommit(Closure $record): void
    {
        DB::afterCommit(static function () use ($record): void {
            try {
                $record();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
