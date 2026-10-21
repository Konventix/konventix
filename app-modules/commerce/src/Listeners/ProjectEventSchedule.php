<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Models\EventSchedule;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;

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
 * schedule from. Idempotent upserts keyed by `event_id`: a redelivery or
 * `event:replay-details` changes nothing. `brand_id` comes from the payload,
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
     * @param  array<string, string>  $facts  what the event carries; the rest of the row stays as it was
     */
    private function upsert(string $brandId, string $eventId, array $facts): void
    {
        $row = EventSchedule::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first() ?? new EventSchedule;

        $row->fill(['event_id' => $eventId, ...$facts]);
        $row->forceFill(['brand_id' => $brandId]);

        if ($row->exists && ! $row->isDirty()) {
            return;
        }

        $row->save();
    }
}
