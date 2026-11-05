<?php

declare(strict_types=1);

namespace Konventix\Staffing\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Staffing\Models\EventSummary;

/**
 * Keeps Staffing's copy of an event (design §3.1) — Agenda's
 * `ProjectEventSummary` shape plus the event's span and each day's
 * sequence.
 *
 * Each event carries a different part of the row, so every handler calls
 * `project()` with only its own payload and the `array_filter` leaves the
 * rest alone. A reschedule or a day change may create the row, because a
 * replay reaches this module in any order and never re-emits creation.
 *
 * Deliberately not gated on the module (Agenda's precedent): a brand that
 * switches Staffing on later must find its events already here.
 */
final class ProjectEventSummary
{
    public function handleCreated(EventCreated $event): void
    {
        $this->project($event->eventId, $event->brandId, slug: $event->slug, name: $event->name, timezone: $event->timezone, startsAt: $event->startsAt, endsAt: $event->endsAt);
    }

    public function handleDetailsUpdated(EventDetailsUpdated $event): void
    {
        $this->project($event->eventId, $event->brandId, slug: $event->slug, name: $event->name);
    }

    public function handleRescheduled(EventRescheduled $event): void
    {
        if ($event->brandId === null) {
            return;
        }

        $this->project($event->eventId, $event->brandId, timezone: $event->timezone, startsAt: $event->startsAt, endsAt: $event->endsAt);
    }

    /**
     * Always the complete current set, so this replaces rather than patches.
     */
    public function handleDaysChanged(EventDaysChanged $event): void
    {
        $days = array_map(static fn (array $day): array => [
            'day_id' => $day['day_id'], 'date' => $day['date'], 'sequence' => $day['sequence'], 'label' => $day['label'] ?? null,
        ], $event->days);

        $this->project($event->eventId, $event->brandId, days: $days);
    }

    /**
     * Each of these events is a state rather than carrying one; unpublishing
     * returns an event to `announced`.
     */
    public function handleLifecycle(EventAnnounced|EventArchived|EventCancelled|EventConcluded|EventPublished|EventStarted|EventStartUndone|EventUnpublished $event): void
    {
        $this->project($event->eventId, $event->brandId, state: match ($event::class) {
            EventAnnounced::class, EventUnpublished::class => 'announced',
            EventPublished::class, EventStartUndone::class => 'published',
            EventStarted::class => 'running',
            EventConcluded::class => 'concluded',
            EventCancelled::class => 'cancelled',
            EventArchived::class => 'archived',
        });
    }

    /**
     * `withoutBrandScope()` and an explicit `brand_id`: the brand comes from
     * the payload, never from ambient context (ADR-0010, ADR-0029).
     *
     * @param  list<array{day_id: string, date: string, sequence: int, label: string|null}>|null  $days
     */
    private function project(string $eventId, string $brandId, ?string $slug = null, ?string $name = null, ?string $timezone = null, ?string $startsAt = null, ?string $endsAt = null, ?string $state = null, ?array $days = null): void
    {
        $summary = EventSummary::withoutBrandScope()->where('brand_id', $brandId)->where('event_id', $eventId)->first()
            ?? new EventSummary(['event_id' => $eventId]);

        $tz = $timezone ?? $summary->timezone ?? (string) config('app.timezone');

        $summary->forceFill(array_filter([
            'brand_id' => $brandId,
            'slug' => $slug,
            'name' => $name,
            'timezone' => $timezone,
            // The event payload gives wall-clock times in the event timezone; store the instant.
            'starts_at' => $startsAt === null ? null : CarbonImmutable::parse($startsAt, $tz)->utc(),
            'ends_at' => $endsAt === null ? null : CarbonImmutable::parse($endsAt, $tz)->utc(),
            'state' => $state,
            'days' => $days,
        ], static fn (mixed $value): bool => $value !== null))->save();
    }
}
