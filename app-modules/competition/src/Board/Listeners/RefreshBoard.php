<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Listeners;

use Illuminate\Support\Facades\Log;
use Konventix\Competition\Actions\AnnounceProjectedEnd;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\Events\CompetitionBoardChanged;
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
 * Ruling P3: the same triggers that move the board also move a
 * competition's projected end — a stage added, drawn, reset or removed, or
 * a competition's own start moved. Rather than every one of those Actions
 * calling `AnnounceProjectedEnd` itself, this listener re-announces after
 * forgetting the cache: for an event that names one competition
 * (`competitionId`), that competition's end; for one that only names the
 * event (`BoardInputChanged`, brand-safe via its own `brandId`), every
 * competition of it. `AnnounceProjectedEnd` is already silent for a draft,
 * a finished or cancelled competition, an unmoved end, and a timeline
 * anchored at now (slice 1, I3) — so this costs nothing on the triggers
 * that never touch timing.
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

        $this->reannounceProjectedEnd($event, $eventId);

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

    private function reannounceProjectedEnd(object $event, string $eventId): void
    {
        if (! property_exists($event, 'brandId') || ! is_string($event->brandId)) {
            return;
        }

        if (property_exists($event, 'competitionId') && is_string($event->competitionId)) {
            $competition = Competition::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->whereKey($event->competitionId)
                ->first();

            if ($competition instanceof Competition) {
                app(AnnounceProjectedEnd::class)->handle($competition);
            }

            return;
        }

        app(AnnounceProjectedEnd::class)->forEvent($event->brandId, $eventId);
    }
}
