<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\GameOps\Models\EventSummary;

/**
 * Keeps GameOps' copy of an event's slug, name, state, timezone and window
 * (#760, ADR-0004): Competition's projection cut down to what the player's
 * server page and `ServerTargets` read. Every handler is an idempotent
 * upsert of the facts it carries, so `event:replay-details --with-state`
 * backfills it in any order. Deliberately not short-circuited on the Pennant
 * gate: a brand that switches GameOps on later must find its events here.
 */
final class ProjectEventSummary
{
    public function handleCreated(EventCreated $event): void
    {
        $this->project($event->eventId, $event->brandId, $event->slug, $event->name, timezone: $event->timezone, startsAt: $event->startsAt, endsAt: $event->endsAt);
    }

    public function handleRescheduled(EventRescheduled $event): void
    {
        if ($event->brandId === null) {
            return;
        }

        $this->project($event->eventId, $event->brandId, timezone: $event->timezone, startsAt: $event->startsAt, endsAt: $event->endsAt);
    }

    public function handleDetailsUpdated(EventDetailsUpdated $event): void
    {
        $this->project($event->eventId, $event->brandId, $event->slug, $event->name);
    }

    /**
     * Event's lifecycle events, Competition's and Agenda's mapping.
     */
    public function handleLifecycle(
        EventAnnounced|EventArchived|EventCancelled|EventConcluded|EventPublished|EventStarted|EventStartUndone|EventUnpublished $event,
    ): void {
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
     * `withoutBrandScope()` and the payload's brand: a contract event is
     * consumed wherever it was fired, so the brand never comes from ambient
     * context (ADR-0010).
     */
    private function project(
        string $eventId,
        string $brandId,
        ?string $slug = null,
        ?string $name = null,
        ?string $state = null,
        ?string $timezone = null,
        ?string $startsAt = null,
        ?string $endsAt = null,
    ): void {
        $summary = EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first() ?? new EventSummary(['event_id' => $eventId]);

        $summary->forceFill(array_filter([
            'brand_id' => $brandId,
            'slug' => $slug,
            'name' => $name,
            'state' => $state,
            'timezone' => $timezone,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ], static fn (?string $value): bool => $value !== null))->save();
    }
}
