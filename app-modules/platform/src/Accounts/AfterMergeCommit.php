<?php

declare(strict_types=1);

namespace Konventix\Platform\Accounts;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An account merge's side effect that must wait for the commit (a cache
 * forget, a dispatched event) and must never undo the news of it (#285).
 *
 * `DB::afterCommit()` holds the callback until the outermost transaction
 * commits and drops it on a rollback, so a preview never runs it. But
 * Laravel runs the callbacks inside `DB::transaction()`'s return path: one
 * that throws surfaces as an exception out of a merge that has already
 * committed, and the callbacks after it never run. So each one reports and
 * carries on, the same report-and-never-throw wall Community's
 * `PushAfterCommit` puts round a room push. Every merge listener that
 * defers work uses this rather than a bare `DB::afterCommit()`.
 */
final class AfterMergeCommit
{
    /**
     * @param  Closure(): mixed  $callback
     */
    public static function run(Closure $callback): void
    {
        DB::afterCommit(static function () use ($callback): void {
            try {
                $callback();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
