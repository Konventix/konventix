<?php

declare(strict_types=1);

namespace Konventix\Community\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Admission\Events\ParticipantAdmitted;
use Konventix\Community\Models\EventSummary;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventRescheduled;

/**
 * Keeps `community_event_summaries`: which events exist on which brand and
 * when they ended (final review C1/I1, 0.21.0). The contract events are the
 * only source (ADR-0004); every handler is an idempotent upsert keyed by
 * `(brand, event)`, so `event:replay-details --with-state` — which re-emits
 * `EventRescheduled` and the current lifecycle event of every event —
 * rebuilds the table in any order.
 *
 * `ParticipantAdmitted` also lists its event: a door can only admit somebody
 * to an event that exists on that brand, so the admission is proof enough,
 * and a replay not yet run never takes a running event's shoutbox down.
 *
 * `closed_at` is written only while it is still empty: a replayed or late
 * second ending (a cancellation after a conclusion) never moves the clock,
 * the same rule `CloseRoomOnEventClosed` follows for rooms.
 *
 * Deliberately **not** short-circuited on the Pennant gate: a brand that
 * switches `community` on mid-season must find its events here already.
 * Brand from the payload, never ambient context (ADR-0010).
 */
final class ProjectEventSummary
{
    public function handleCreated(EventCreated $event): void
    {
        $this->project($event->brandId, $event->eventId, null, $event->name, $event->startsAt, $event->endsAt, $event->timezone);
    }

    /** A payload without a brand has no row it could safely create; the replay always carries one. */
    public function handleRescheduled(EventRescheduled $event): void
    {
        if ($event->brandId !== null) {
            $this->project($event->brandId, $event->eventId, null, null, $event->startsAt, $event->endsAt, $event->timezone);
        }
    }

    public function handleAdmitted(ParticipantAdmitted $event): void
    {
        $this->project($event->brandId, $event->eventId);
    }

    public function handleConcluded(EventConcluded $event): void
    {
        $this->project($event->brandId, $event->eventId, $event->concludedAt);
    }

    public function handleCancelled(EventCancelled $event): void
    {
        $this->project($event->brandId, $event->eventId, $event->cancelledAt);
    }

    /**
     * `$startsAt` / `$endsAt` are the payload's wall-clock strings and become
     * instants through the event's own timezone (ADR-0027); the name and the
     * window are what a contact list prints and prefers (#655, D-BDG-05).
     */
    private function project(string $brandId, string $eventId, ?string $closedAt = null, ?string $name = null, ?string $startsAt = null, ?string $endsAt = null, ?string $timezone = null): void
    {
        $summary = EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first() ?? new EventSummary(['event_id' => $eventId]);

        $summary->forceFill(['brand_id' => $brandId]);

        if ($name !== null) {
            $summary->forceFill(['name' => $name]);
        }

        if ($startsAt !== null && $endsAt !== null && $timezone !== null) {
            $summary->forceFill([
                'starts_at' => CarbonImmutable::parse($startsAt, $timezone)->utc(),
                'ends_at' => CarbonImmutable::parse($endsAt, $timezone)->utc(),
            ]);
        }

        if ($closedAt !== null && $summary->closed_at === null) {
            $summary->forceFill(['closed_at' => CarbonImmutable::parse($closedAt)->utc()]);
        }

        $summary->save();
    }
}
