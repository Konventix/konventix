<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\Events\CompetitionBoardChanged;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Models\Competition;
use Throwable;

/**
 * Forget and ping (board design §6): one listener for every input of the
 * board. It forgets the event's cached boards and broadcasts
 * `CompetitionBoardChanged` with a fresh version. Every trigger is already
 * dispatched after commit, so a rolled-back write never pings. Not gated:
 * forgetting a cache key of a brand without the module costs nothing, and
 * the board's own endpoints are gated.
 *
 * Ruling P3: the projected end is re-announced only after a competition's
 * start moves — `CompetitionRescheduled` — never on the other fourteen
 * triggers this listener also reacts to. A stage being added, drawn, reset
 * or removed re-announces from the Action itself, in the same
 * `DB::afterCommit()` closure that dispatches `BoardInputChanged`, the
 * pattern `CreatePause`/`UpdatePause`/`DeletePause` already use — not from
 * here, so this listener stays a plain forget-and-ping for everything but
 * a start move.
 */
final class RefreshBoard
{
    public function handle(object $event): void
    {
        $eventId = $this->eventIdOf($event);

        if ($eventId === null) {
            return;
        }

        app(BoardCache::class)->forget($eventId);

        if ($event instanceof CompetitionRescheduled) {
            $this->reannounceProjectedEnd($event);
        }

        try {
            event(new CompetitionBoardChanged($eventId, (int) now()->getTimestampMs()));
        } catch (Throwable $e) {
            report($e);
            Log::warning('Competition board broadcast failed', ['event_id' => $eventId, 'failure' => $e::class]);
        }
    }

    private function eventIdOf(object $event): ?string
    {
        if (property_exists($event, 'eventId') && is_string($event->eventId)) {
            return $event->eventId;
        }

        if (property_exists($event, 'competitionId') && is_string($event->competitionId)) {
            $eventId = Competition::withoutBrandScope()->whereKey($event->competitionId)->value('event_id');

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
