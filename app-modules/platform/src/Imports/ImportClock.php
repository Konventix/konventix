<?php

declare(strict_types=1);

namespace Konventix\Platform\Imports;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Backdates everything the callback's chain stamps with now() — the
 * registration, the admission, the seat claim, the projections (spec §4.3).
 * Carbon's test clock is process state: it is restored in `finally`, and
 * Platform resets it on Octane's RequestTerminated as a second line.
 */
final class ImportClock
{
    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function at(CarbonInterface $utc, callable $callback): mixed
    {
        $previous = Carbon::hasTestNow() ? Carbon::getTestNow() : null;
        Carbon::setTestNow(Carbon::instance($utc)->utc());

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($previous);
        }
    }
}
