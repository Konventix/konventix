<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Listeners;

use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\BoardPingCoalescer;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Models\Competition;

/**
 * Forget and ping (board design §6, #374): one listener for every input of
 * the board. It forgets the event's cached boards at once and records the
 * event in the request-scoped `BoardPingCoalescer`, which queues one
 * `CompetitionBoardChanged` per event after commit, when the request or job
 * ends. The console's `useBoardFeed.ts` refetches on that ping and keeps its
 * 60-second poll as the fallback. Not gated: forgetting a cache key of a
 * brand without the module costs nothing, and the channel and the board's
 * own endpoints are gated. A competition's name, slug or event changing
 * (`CompetitionDetailsChanged`) is one of the inputs; a move to another
 * event forgets and pings the old event's board as well (#332). A draft's
 * rename is not an input: `CompetitionDetailsChanged` also fires for drafts
 * since 0.23.4 (R1, for Sponsoring), but a draft is on no board, so the
 * listener skips the forget and the ping when the event's status is `draft`.
 *
 * The coalescer is resolved inside `handle()`, never injected: the event
 * dispatcher builds listeners with the worker's base container, and a
 * scoped binding from there is not this request's (`.ai/rules/listeners.md`).
 *
 * Ruling P3: the projected end is re-announced only after a competition's
 * start moves — `CompetitionRescheduled` — never on the other fourteen
 * triggers this listener also reacts to. A stage being added, drawn, reset
 * or removed re-announces from the Action itself, in the same
 * `DB::afterCommit()` closure that dispatches `BoardInputChanged`, the
 * pattern `CreatePause`/`UpdatePause`/`DeletePause` already use — not from
 * here, so this listener stays a plain forget-and-ping for everything but a
 * start move.
 */
final class RefreshBoard
{
    public function handle(object $event): void
    {
        if ($event instanceof CompetitionDetailsChanged && $event->status === 'draft') {
            return;
        }

        $eventId = $this->eventIdOf($event);

        if ($eventId === null) {
            return;
        }

        app(BoardCache::class)->forget($eventId);

        if ($event instanceof CompetitionRescheduled) {
            $this->reannounceProjectedEnd($event);
        }

        // An event move leaves the old event's board stale too (#332).
        if ($event instanceof CompetitionDetailsChanged && $event->previousEventId !== null) {
            app(BoardCache::class)->forget($event->previousEventId);
            app(BoardPingCoalescer::class)->touch($event->previousEventId);
        }

        app(BoardPingCoalescer::class)->touch($eventId);
    }

    private function eventIdOf(object $event): ?string
    {
        if (property_exists($event, 'eventId') && is_string($event->eventId)) {
            return $event->eventId;
        }

        if (property_exists($event, 'competitionId') && is_string($event->competitionId)) {
            $query = Competition::withoutBrandScope()->whereKey($event->competitionId);

            if (property_exists($event, 'brandId') && is_string($event->brandId)) {
                $query->where('brand_id', $event->brandId);
            }

            $eventId = $query->value('event_id');

            return is_string($eventId) ? $eventId : null;
        }

        return null;
    }

    private function reannounceProjectedEnd(CompetitionRescheduled $event): void
    {
        $competition = Competition::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->whereKey($event->competitionId)
            ->first();

        if ($competition instanceof Competition) {
            app(AnnounceProjectedEnd::class)->handle($competition);
        }
    }
}
