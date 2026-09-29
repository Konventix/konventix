<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Listeners;

use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Models\Competition;

/**
 * Forget, no longer ping (board design §6, ruling P6, dated 2026-09-29): one
 * listener for every input of the board. It forgets the event's cached
 * boards; it does not dispatch `CompetitionBoardChanged` any more.
 *
 * The channel can never authorise on the admin host today (no
 * `/admin/broadcasting/auth` route) and, even once it can, a ping would
 * reach whichever Reverb app is ambient on the worker rather than an
 * operator-level one that does not exist yet (final review I1). Until that
 * application exists (follow-up issue), the board's only refresh path is
 * `useBoardFeed.ts`'s 60-second poll — the guaranteed path ruling 9 already
 * named. Cost of turning the ping off: the board can be up to 60 s stale.
 * `CompetitionBoardChanged`, `BoardChannel` and the `routes/channels.php`
 * registration stay in place, dormant, so the follow-up only has to add the
 * auth route and this dispatch back.
 *
 * Ruling P3: the projected end is re-announced only after a competition's
 * start moves — `CompetitionRescheduled` — never on the other fourteen
 * triggers this listener also reacts to. A stage being added, drawn, reset
 * or removed re-announces from the Action itself, in the same
 * `DB::afterCommit()` closure that dispatches `BoardInputChanged`, the
 * pattern `CreatePause`/`UpdatePause`/`DeletePause` already use — not from
 * here, so this listener stays a plain forget for everything but a start
 * move.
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
