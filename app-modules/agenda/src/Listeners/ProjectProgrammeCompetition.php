<?php

declare(strict_types=1);

namespace Konventix\Agenda\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Agenda\Enums\CompetitionBlockState;
use Konventix\Agenda\Models\CompetitionEntry;
use Konventix\Agenda\Models\ProgrammeCompetition;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Events\CompetitionPublished;
use Konventix\Competition\Events\CompetitionRescheduled;
use Konventix\Competition\Events\CompetitionUnpublished;
use LogicException;

/**
 * Keeps `agenda_competitions`, Agenda's read model of the event's publicly
 * announced competitions (timetable design §4.5, D-AGD-03), in step with
 * Competition's seven contract events. Every
 * `Konventix\Competition\Events\*` import is the one sanctioned
 * cross-module dependency (ADR-0004); nothing past this line sees
 * Competition's models.
 *
 * `handleEndProjected()` guards against the one ordering hazard the other
 * handlers do not have: a competition's start and its projected end
 * are announced by two separate events (board design §14, controller ruling
 * P3), so a start move and its fresh end can cross in flight. A projected
 * end earlier than the block's own current start is stale and is dropped
 * silently — the block keeps its old end rather than one that would show
 * before its own start — and the fresh end the start move provokes lands
 * right after.
 *
 * Only the read model is touched, with one exception. The organizer's
 * selection (`CompetitionEntry`, D-AGD-02) belongs to the programme editor,
 * and Competition may not delete it: unpublishing removes the block, and
 * republishing brings it back where the organizer put it. When a competition
 * moves to another event (`CompetitionDetailsChanged` with a
 * `previousEventId`, #332), Agenda deletes its own selection entry of the
 * old programme, since that programme no longer lists the competition.
 *
 * Every handler is idempotent — a replayed lifecycle event or a second run
 * of `competition:announce-competitions` leaves the same row. The row is
 * found by `competition_id` alone, the column the table is unique on: a
 * competition announced again under another brand id (a replay, a fixture,
 * the backfill) finds its row and takes the payload's brand, rather than
 * missing it and inserting a second row the unique index refuses (#605, the
 * shape of #589). A writer that inserts between the read and the write is
 * met by the unique violation, in a savepoint, and the row it left is
 * updated instead.
 *
 * Deliberately **not** short-circuited on the Pennant gate, the reasoning
 * `ProjectEventSummary` gives: a brand that switches Agenda on after its
 * tournaments were published must find them selectable, not wait for
 * somebody to run a backfill. Nothing *acts* on this row while the module
 * is off; it holds a name and a time the competition's own public page
 * already shows.
 *
 * `withoutBrandScope()` and the payload's `brandId` throughout: a contract
 * event is handled wherever it was fired — a console command, a queued job,
 * a request on the operator admin host where the scope hardens to zero rows
 * (ADR-0029) — and the deferred `afterCommit()` dispatch restores no brand
 * context (ADR-0010).
 */
final class ProjectProgrammeCompetition
{
    public function handlePublished(CompetitionPublished $event): void
    {
        $this->upsert(
            brandId: $event->brandId,
            eventId: $event->eventId,
            competitionId: $event->competitionId,
            name: $event->name,
            slug: $event->slug,
            startsAt: $event->startsAt,
            state: CompetitionBlockState::Published,
        );
    }

    /**
     * Moves an existing block only. The event carries no name, so an unknown
     * competition cannot be created from it; the backfill is the repair.
     *
     * Final review, M1: the stored end is never left before the new start.
     * `handleEndProjected`'s guard only filters an *incoming* end that
     * arrives stale; it does nothing about an end already stored when the
     * start itself moves past it — a plan write, a pause write or P3's own
     * fresh re-announcement usually follows a start move within the same
     * request and heals this in-process, but nothing guarantees it (a
     * `false` from `AnnounceProjectedEnd`, or a cleared start). So a start
     * at or after the block's own end, or a start cleared altogether, nulls
     * the end here rather than leave the block reading as though it closed
     * before it opened — open-ended is what a block with no end yet has
     * always meant.
     */
    public function handleRescheduled(CompetitionRescheduled $event): void
    {
        $row = $this->find($event->competitionId);

        if ($row === null) {
            return;
        }

        $startsAt = self::instant($event->startsAt);
        $endsAt = $row->ends_at;

        if ($startsAt === null || ($endsAt !== null && $startsAt->greaterThanOrEqualTo($endsAt))) {
            $endsAt = null;
        }

        $row->forceFill(['starts_at' => $startsAt, 'ends_at' => $endsAt])->save();
    }

    /**
     * Competition renamed, re-slugged or moved an announced competition
     * (#332). Updates an existing block only — the event is not a lifecycle
     * event, so an unknown competition is the backfill's to learn — and
     * leaves the start to `CompetitionRescheduled`.
     *
     * An event move deletes the organizer's selection in the old programme
     * rather than re-keying it: a move is possible only before anybody
     * entered, and the new programme's organizer decides placement. A replay
     * rewrites the same row and finds no selection left to delete.
     */
    public function handleDetailsChanged(CompetitionDetailsChanged $event): void
    {
        $row = $this->find($event->competitionId);

        // Before the early return: an unpublished competition has no row, yet
        // its old programme's selection must go with the move, or the editor
        // shows it as withdrawn for good once it is republished.
        if ($event->previousEventId !== null && $event->previousEventId !== $event->eventId) {
            $this->forgetSelection($event->competitionId, $event->previousEventId);
        }

        if ($row === null) {
            return;
        }

        $row->forceFill([
            'event_id' => $event->eventId,
            'name' => $event->name,
            'slug' => $event->slug,
        ])->save();
    }

    /**
     * Strikes an existing block and keeps it (D-AGD-08's reasoning). A
     * competition cancelled straight from draft was never announced and has
     * no block here — the event's own docblock warns of exactly this — so an
     * unknown competition is ignored rather than created.
     */
    public function handleCancelled(CompetitionCancelled $event): void
    {
        $row = $this->find($event->competitionId);

        if ($row === null) {
            return;
        }

        $row->forceFill(['state' => CompetitionBlockState::Cancelled])->save();
    }

    /**
     * Removes the block from the programme at once (competition design §14).
     * The organizer's `CompetitionEntry` stays: the editor shows it as
     * withdrawn, and a republish restores it.
     */
    public function handleUnpublished(CompetitionUnpublished $event): void
    {
        $this->find($event->competitionId)?->delete();
    }

    /**
     * Competition board design §8.3: the projected end closes the block.
     * Ungated like the rest of this listener. A competition this read model
     * never heard of is ignored — its publication, or the backfill, brings
     * the row, and the next projection brings the end.
     *
     * Guards against a stale end (class docblock): a projected end earlier
     * than the row's own current start is dropped, silently, and the old
     * end stands — `CompetitionRescheduled` and this event are not one
     * transaction, so a start move's own fresh re-announcement (P3) can
     * arrive after a late, now-superseded end computed under the old start.
     * A row with no start yet has nothing to guard against, so an
     * unscheduled block's end is always taken.
     */
    public function handleEndProjected(CompetitionEndProjected $event): void
    {
        $row = $this->find($event->competitionId);

        if ($row === null) {
            return;
        }

        $endsAt = self::instant($event->projectedEndsAt);

        if ($row->starts_at !== null && $endsAt !== null && $endsAt->lessThan($row->starts_at)) {
            return;
        }

        $row->forceFill(['ends_at' => $endsAt])->save();
    }

    /**
     * The backfill's restatement: `announced: false` (a draft, or cancelled
     * before it was ever published) unlearns the competition; otherwise the
     * row is written as `CompetitionPublished` would write it, struck when
     * Competition says it is cancelled.
     */
    public function handleAnnounced(CompetitionAnnounced $event): void
    {
        if (! $event->announced) {
            $this->find($event->competitionId)?->delete();

            return;
        }

        $this->upsert(
            brandId: $event->brandId,
            eventId: $event->eventId,
            competitionId: $event->competitionId,
            name: $event->name,
            slug: $event->slug,
            startsAt: $event->startsAt,
            state: $event->status === 'cancelled' ? CompetitionBlockState::Cancelled : CompetitionBlockState::Published,
        );
    }

    /**
     * By `competition_id` alone: that is the table's unique key, a ULID minted
     * by Competition, so one competition has one row whatever brand a payload
     * names. Adding the brand to the lookup made a row filed under another
     * brand invisible to it (#605).
     */
    private function find(string $competitionId): ?ProgrammeCompetition
    {
        return ProgrammeCompetition::withoutBrandScope()
            ->where('competition_id', $competitionId)
            ->first();
    }

    /**
     * Keyed on `competition_id`, so a replay rewrites the same row. Every
     * field is written, `null` included: the payload is the whole truth
     * about the block, and a start Competition has cleared must clear here.
     * The payload's brand is the writer's say and wins over the brand the row
     * was filed under.
     *
     * A writer that inserts the row between the read and the write meets the
     * unique index; the violation is caught in a savepoint (so a surrounding
     * transaction survives it) and the row the rival left is updated instead.
     */
    private function upsert(
        string $brandId,
        string $eventId,
        string $competitionId,
        string $name,
        string $slug,
        ?string $startsAt,
        CompetitionBlockState $state,
    ): void {
        $attributes = [
            'competition_id' => $competitionId,
            'brand_id' => $brandId,
            'event_id' => $eventId,
            'name' => $name,
            'slug' => $slug,
            'starts_at' => self::instant($startsAt),
            'state' => $state,
        ];

        $row = $this->find($competitionId) ?? new ProgrammeCompetition;
        $previousEventId = $row->exists ? $row->event_id : null;

        try {
            DB::transaction(static fn (): bool => $row->forceFill($attributes)->save());
        } catch (UniqueConstraintViolationException) {
            $row = $this->find($competitionId)
                ?? throw new LogicException("Programme competition [{$competitionId}] vanished after a unique violation.");
            $previousEventId = $row->event_id;

            $row->forceFill($attributes)->save();
        }

        // A move the lifecycle never told us about (made before #332, or its
        // event lost) reaches the row through the backfill: the old event's
        // selection goes exactly as `handleDetailsChanged` removes it, or
        // that programme's editor keeps showing it as "Unpublished in
        // Competition" long after the repair (#337 M2).
        if ($previousEventId !== null && $previousEventId !== $eventId) {
            $this->forgetSelection($competitionId, $previousEventId);
        }
    }

    /**
     * By the selection's unique key, `(event_id, competition_id)`: the
     * organizer's entry in `$eventId`'s programme goes whichever brand it was
     * filed under (the same reasoning as `find()`).
     */
    private function forgetSelection(string $competitionId, string $eventId): void
    {
        CompetitionEntry::withoutBrandScope()
            ->where('competition_id', $competitionId)
            ->where('event_id', $eventId)
            ->delete();
    }

    /**
     * Anchored to UTC, the way `SaveAgendaItem` anchors an item's times, so
     * the stored moment is the one Competition meant whatever offset its
     * ISO-8601 string carried.
     */
    private static function instant(?string $iso): ?CarbonImmutable
    {
        return $iso === null ? null : CarbonImmutable::parse($iso)->utc();
    }
}
