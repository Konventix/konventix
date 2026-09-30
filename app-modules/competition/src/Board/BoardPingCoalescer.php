<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Board\Events\CompetitionBoardChanged;

/**
 * One board ping per event per request or job (#374, D-RVB-05).
 *
 * `RefreshBoard` calls `touch()` for every board input change; a planned
 * round alone is 32 of them. The event is recorded after the surrounding
 * transaction commits (dropped with a rollback, at once outside one), and
 * every record per event registers the same named `defer()` callback (the
 * framework keeps one per name), which queues one `CompetitionBoardChanged` when the request's response is out,
 * the queue job's attempt ends or the artisan command finishes — the
 * framework flushes its scoped `DeferredCallbackCollection` at each of
 * those. `always: true`: what was recorded has committed, so a later
 * failure of the same job must not swallow a true ping.
 *
 * Bound `scoped()`, never `singleton()`: under Octane a singleton would carry
 * one request's pending set into the next and silently skip that request's
 * ping. Resolve it at call time (`app(BoardPingCoalescer::class)`).
 */
final class BoardPingCoalescer
{
    /**
     * @var array<string, true>
     */
    private array $pending = [];

    public function touch(string $eventId): void
    {
        DB::afterCommit(function () use ($eventId): void {
            $this->pending[$eventId] = true;

            // No "already pending" guard: the framework can discard deferred
            // callbacks without running them (`CommandFinished` fired by an
            // `Artisan::call()` inside an HTTP request), which would leave
            // such a guard set and swallow every later ping. The name makes
            // the collection keep one callback per event.
            defer(fn () => $this->send($eventId), 'competition.board-ping.'.$eventId, always: true);
        });
    }

    /**
     * The events recorded in this scope and not sent yet.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        return array_keys($this->pending);
    }

    private function send(string $eventId): void
    {
        unset($this->pending[$eventId]);

        event(new CompetitionBoardChanged($eventId, (int) now()->getTimestampMs()));
    }
}
