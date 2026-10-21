<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use LogicException;

/**
 * Feeds Commerce's event-schedule read model (`commerce_event_schedules`,
 * F5c, D-COM-32, ADR-0004) from Event's contract events. Registered in
 * `CommerceServiceProvider::registerListeners()`; Commerce needs the start,
 * the zone and the name of an event for exactly one thing — the reminder the
 * day before a pickup — and never reads Event's tables for it.
 *
 * Each handler carries only what its own event carries, the way Admission's
 * `ProjectEventSummary` does: `EventRescheduled` has times but no name,
 * `EventDetailsUpdated` a name but no times, so neither erases what the other
 * set. `EventCreated` and `EventRescheduled` may create the row (a replay
 * fires the schedule first); the name and cancellation handlers do too, a row
 * with a name only is a legitimate partial state that `isKnown()` refuses to
 * schedule from. Idempotent upserts keyed by `event_id` alone (the unique
 * key): a redelivery, an event announced again — even under another brand, as
 * a replay or a fixture does — or `event:replay-details` never inserts a second
 * row and changes nothing it was not told. `brand_id` comes from the payload,
 * never from ambient context (ADR-0010).
 *
 * `EventCancelled` is only replayed with `--with-state`; an event cancelled
 * before this table existed is reminded about until that replay has run.
 *
 * Core module (never gated) — no `ShortCircuitsInactiveModule`.
 */
final class ProjectEventSchedule
{
    public function handleCreated(EventCreated $event): void
    {
        $this->upsert($event->brandId, $event->eventId, [
            'name' => $event->name,
            'starts_at' => $event->startsAt,
            'timezone' => $event->timezone,
        ]);
    }

    /**
     * Times and zone, no name. A payload without a brand (events stored
     * before it was added) cannot be filed under one and is ignored; the
     * replay carries it.
     */
    public function handleRescheduled(EventRescheduled $event): void
    {
        if ($event->brandId === null) {
            return;
        }

        $this->upsert($event->brandId, $event->eventId, [
            'starts_at' => $event->startsAt,
            'timezone' => $event->timezone,
        ]);
    }

    /**
     * A name, no times.
     */
    public function handleDetailsUpdated(EventDetailsUpdated $event): void
    {
        $this->upsert($event->brandId, $event->eventId, ['name' => $event->name]);
    }

    public function handleCancelled(EventCancelled $event): void
    {
        $this->upsert($event->brandId, $event->eventId, ['cancelled_at' => $event->cancelledAt]);
    }

    /**
     * One row per event, found by `event_id` alone: an event id is a global
     * ULID, and the unique index is on it. Looking it up under the payload's
     * brand as well missed a row the same event had been filed under before
     * (an event announced again with another brand — a replay, a fixture) and
     * inserted a second one into the index. The payload's brand is the
     * writer's say and wins; the facts it carries overwrite, the others stay.
     * A concurrent writer that inserts between the read and the write is met
     * by the unique violation (in a savepoint, so a surrounding transaction
     * survives it) and the row it left is updated instead.
     *
     * @param  array<string, string>  $facts  what the event carries; the rest of the row stays as it was
     */
    private function upsert(string $brandId, string $eventId, array $facts): void
    {
        $row = $this->rowOf($eventId) ?? new EventSchedule;

        $this->apply($row, $brandId, $eventId, $facts);

        if ($row->exists && ! $row->isDirty()) {
            return;
        }

        try {
            DB::transaction(static fn (): bool => $row->save());
        } catch (UniqueConstraintViolationException) {
            $raced = $this->rowOf($eventId) ?? throw new LogicException("Event schedule [{$eventId}] vanished after a unique violation.");

            $this->apply($raced, $brandId, $eventId, $facts);
            $raced->save();
        }
    }

    private function rowOf(string $eventId): ?EventSchedule
    {
        return EventSchedule::withoutBrandScope()->where('event_id', $eventId)->first();
    }

    /**
     * @param  array<string, string>  $facts
     */
    private function apply(EventSchedule $row, string $brandId, string $eventId, array $facts): void
    {
        $row->fill(['event_id' => $eventId, ...$facts]);
        $row->forceFill(['brand_id' => $brandId]);
    }
}
