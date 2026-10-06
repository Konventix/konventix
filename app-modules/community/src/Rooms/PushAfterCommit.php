<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Dispatches a live-state push once the row it describes is durable, and
 * never throws into whoever changed the row (spec A5, #352).
 *
 * `DB::afterCommit()` holds the callback until the outermost transaction
 * commits and drops it when that one rolls back — a lock, a close or a mute
 * the desk's own transaction took back was never true and must not reach a
 * browser. The push itself is `BroadcastToRoom`'s, which reports and counts a
 * failed send; this is the last wall for anything else a listener throws, so
 * a Reverb outage or a broken listener cannot fail a close, the listeners
 * that follow a match, or the desk's lock and mute after they committed. One
 * place, because the observer and the two mute Actions would otherwise each
 * grow their own copy of the same try/catch.
 */
final class PushAfterCommit
{
    public static function dispatch(object $event): void
    {
        DB::afterCommit(static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
