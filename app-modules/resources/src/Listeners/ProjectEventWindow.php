<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Actions\ShiftEventBookings;
use Konventix\Resources\Models\ResourceEventWindow;

/**
 * Keeps Resources' copy of when each event runs and what it is called
 * (ADR-0004: this module may not read Event's models, so it projects what
 * it needs).
 *
 * Event's payloads carry wall-clock strings plus an IANA zone (ADR-0027).
 * The window stores the UTC *instants* those name, because the booking
 * constraint compares `timestamp` columns holding UTC — parsing the strings
 * without the zone, as this listener did before S0, put every Berlin event
 * two hours early.
 *
 * One upsert keyed on `(brand_id, event_id)` — the table's unique index —
 * so creation, reschedule and replay converge on one row. A reschedule
 * that names its brand can create the row (the replay command's backfill
 * path); one that does not falls back to the brand of the existing window
 * and is dropped when there is none, because there is nothing to file it
 * under. Details only ever *name* a row that exists: without times there
 * is no window to create.
 *
 * A reschedule also moves the event's occupying bookings from the old to the
 * new window (ShiftEventBookings, #28).
 *
 * The window also carries whether the event may be named on a public page
 * (D-RES-07): `visibility` off `EventCreated` and `EventDetailsUpdated`,
 * `public_since` off `EventAnnounced` and `EventPublished` (the first moment
 * the event left `Draft`; nothing clears it, because `UnpublishEvent` returns
 * an event to `Announced`, where its landing page still resolves) and
 * `archived_at` off `EventArchived` — the same three facts Registration's
 * `ProjectEventSummary` keeps for `/shop`. Each change bumps the event's
 * `seating:{event}` cache scope after commit, so the public seat plan stops
 * or starts being served on the next request.
 *
 * And whether the organizer lets people who opted in be named on the plan
 * (ADR-0089 §2), `seat_names_public` off `EventSeatNamesPolicyChanged` — the
 * complete current value, so a replay converges. It only *names* a window that
 * exists, like the details; the same bump follows, which is how a switch
 * turned off takes the names out of the cached occupancy on the next read.
 * Its sibling `seat_names_attendees` (#817, ADR-0089, amendment #817) rides on the same
 * event: whether a signed-in attendee sees every occupied place's handle.
 *
 * The window also carries the event's zone (`timezone`, off `EventCreated` and
 * `EventRescheduled`, #614) and whether it was cancelled (`cancelled_at`, off
 * `EventCancelled`): the row-seat reminders are due at 09:00 on the event's own
 * clock and not sent for a cancelled event.
 *
 * `concluded_at` (off `EventConcluded`), `archived_at` and `cancelled_at` are
 * the three facts that close an event for self-service seat changes
 * (`ResourceEventWindow::isClosed()`, D-RES-15, ADR-0092, #622). Each is an
 * idempotent write that only *names* a window that exists, so `event:replay-details
 * --with-state` — which re-announces the schedule first and then exactly the
 * one lifecycle event of the event's current state — rebuilds all three, and an
 * event that was archived without a window ever hearing of its conclusion
 * closes on `EventArchived` alone.
 *
 * Deliberately **not** short-circuited on the Pennant gate, unlike claim
 * fulfilment: a brand that switches Resources on mid-event must find the
 * window already there, or its first booking would have no interval to use.
 */
final class ProjectEventWindow
{
    public function handleCreated(EventCreated $event): void
    {
        $this->upsert($event->eventId, $event->brandId, [
            'starts_at' => $this->instant($event->startsAt, $event->timezone),
            'ends_at' => $this->instant($event->endsAt, $event->timezone),
            'name' => $event->name,
            'slug' => $event->slug,
            'timezone' => $event->timezone,
            ...$this->visibilityOf($event->visibility),
        ]);

        $this->bumpPublicSeatplan($event->brandId, $event->eventId);
    }

    public function handleRescheduled(EventRescheduled $event): void
    {
        $brandId = $event->brandId ?? ResourceEventWindow::withoutBrandScope()
            ->where('event_id', $event->eventId)
            ->value('brand_id');

        if (! is_string($brandId)) {
            return;
        }

        $old = ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $event->eventId)
            ->first(['starts_at', 'ends_at']);

        $startsAt = $this->instant($event->startsAt, $event->timezone);
        $endsAt = $this->instant($event->endsAt, $event->timezone);

        $this->upsert($event->eventId, $brandId, ['starts_at' => $startsAt, 'ends_at' => $endsAt, 'timezone' => $event->timezone]);

        // No old window (a replay creating it) or an unchanged one: nothing to move.
        if ($old !== null && ($old->starts_at->utc()->format('Y-m-d H:i:s') !== $startsAt || $old->ends_at->utc()->format('Y-m-d H:i:s') !== $endsAt)) {
            app(ActionDispatcher::class)->as(Actor::system('resources:event-reschedule'))->dispatch(
                ShiftEventBookings::class,
                $brandId,
                $event->eventId,
                $old->starts_at,
                $old->ends_at,
                $startsAt,
                $endsAt,
            );
        }
    }

    public function handleDetailsUpdated(EventDetailsUpdated $event): void
    {
        ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->update(['name' => $event->name, 'slug' => $event->slug, ...$this->visibilityOf($event->visibility)]);

        $this->bumpPublicSeatplan($event->brandId, $event->eventId);
    }

    /**
     * The event left `Draft` (D-RES-07). Both transitions count, as for
     * Registration's `public_since`: an announced event's landing page
     * resolves. The *first* moment is the fact, so a second transition does
     * not move it.
     */
    public function handleAnnounced(EventAnnounced $event): void
    {
        $this->markPublic($event->eventId, $event->brandId, $event->announcedAt);
    }

    public function handlePublished(EventPublished $event): void
    {
        $this->markPublic($event->eventId, $event->brandId, $event->publishedAt);
    }

    public function handleArchived(EventArchived $event): void
    {
        ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->update(['archived_at' => $event->archivedAt]);

        $this->bumpPublicSeatplan($event->brandId, $event->eventId);
    }

    /**
     * The event will not take place: its row-seat reminders stop (#614). The
     * window stays, with its bookings — releasing them is the event's
     * cancellation business, not this projection's. `event:replay-details
     * --with-state` carries the cancellation of events older than the column.
     */
    public function handleCancelled(EventCancelled $event): void
    {
        ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->update(['cancelled_at' => $this->instant($event->cancelledAt, 'UTC')]);
    }

    /**
     * The event has ended (D-RES-15, ADR-0092): from now on a buyer or holder
     * changes no seat. The first value stays — `whereNull` — so a replay, which
     * carries the stored instant, or a second delivery moves nothing. A window
     * that is not there is not created: without times there is no interval to
     * give it, and the replay that creates it announces the schedule first.
     * Unlike the public listing's facts, a closing changes nothing the public
     * plan shows, so no cache scope is bumped.
     */
    public function handleConcluded(EventConcluded $event): void
    {
        ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->whereNull('concluded_at')
            ->update(['concluded_at' => $this->instant($event->concludedAt, 'UTC')]);
    }

    public function handleSeatNamesPolicyChanged(EventSeatNamesPolicyChanged $event): void
    {
        ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->update([
                'seat_names_public' => $event->seatNamesPublic,
                'seat_names_attendees' => $event->seatNamesAttendees,
            ]);

        $this->bumpPublicSeatplan($event->brandId, $event->eventId);
    }

    private function markPublic(string $eventId, string $brandId, string $since): void
    {
        $rows = ResourceEventWindow::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNull('public_since')
            ->update(['public_since' => $since]);

        if ($rows > 0) {
            $this->bumpPublicSeatplan($brandId, $eventId);
        }
    }

    /**
     * A payload without the visibility (it was added to the contract events
     * after they existed) leaves what is projected alone rather than
     * blanking the column.
     *
     * @return array<string, string>
     */
    private function visibilityOf(?string $visibility): array
    {
        return $visibility === null ? [] : ['visibility' => $visibility];
    }

    /**
     * A query-builder update fires no model event, so the public seat-plan
     * cache (`seating:{event}`) is bumped by hand, after the commit.
     */
    private function bumpPublicSeatplan(string $brandId, string $eventId): void
    {
        app(BrandCache::class)->bumpScopeAfterCommit($brandId, 'seating:'.$eventId);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function upsert(string $eventId, string $brandId, array $values): void
    {
        // A raw upsert bypasses HasUlids and BelongsToBrand's creating hook,
        // so the id and the brand are written explicitly — brand_id from the
        // payload, never from ambient context (ADR-0010).
        ResourceEventWindow::withoutBrandScope()->upsert(
            [['id' => (string) Str::ulid(), 'brand_id' => $brandId, 'event_id' => $eventId, ...$values]],
            ['brand_id', 'event_id'],
            array_keys($values),
        );
    }

    /**
     * The wall-clock string in its zone, as a UTC instant string for a
     * `timestamp` column (ADR-0027: conversion at the read/projection
     * boundary, never inline in consuming code).
     */
    private function instant(string $wallClock, string $timezone): string
    {
        return Date::parse($wallClock, $timezone)->utc()->format('Y-m-d H:i:s');
    }
}
