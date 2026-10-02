<?php

declare(strict_types=1);

namespace Konventix\Gallery\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Gallery\Models\EventSummary;

/**
 * Keeps Gallery's `gallery_event_summaries` — Sponsoring's projection plus
 * the slug, cut down to name, slug, zone and window.
 *
 * Every handler is an idempotent upsert that writes only what its event
 * carries, so `event:replay-details` (which re-emits `EventRescheduled`
 * with the brand, then `EventDetailsUpdated`) rebuilds a row in any order.
 *
 * Deliberately **not** short-circuited on the Pennant gate: a brand that
 * switches Gallery on mid-season must find its events already here, or
 * the event page would 404 until each event was edited.
 */
final class ProjectEventSummary
{
    public function handleCreated(EventCreated $event): void
    {
        $this->project($event->eventId, $event->brandId, name: $event->name, slug: $event->slug, timezone: $event->timezone, startsAt: $event->startsAt, endsAt: $event->endsAt);
    }

    public function handleDetailsUpdated(EventDetailsUpdated $event): void
    {
        $this->project($event->eventId, $event->brandId, name: $event->name, slug: $event->slug);
    }

    /**
     * A payload without a brand has no row it could safely create; the
     * replay always carries one.
     */
    public function handleRescheduled(EventRescheduled $event): void
    {
        if ($event->brandId === null) {
            return;
        }

        $this->project($event->eventId, $event->brandId, timezone: $event->timezone, startsAt: $event->startsAt, endsAt: $event->endsAt);
    }

    /**
     * `withoutBrandScope()` and the payload's brand: a contract event is
     * consumed wherever it was fired — a console request on the admin host,
     * a command — so the brand never comes from ambient context (ADR-0010).
     */
    private function project(
        string $eventId,
        string $brandId,
        ?string $name = null,
        ?string $slug = null,
        ?string $timezone = null,
        ?string $startsAt = null,
        ?string $endsAt = null,
    ): void {
        $summary = EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->first() ?? new EventSummary(['event_id' => $eventId]);

        $zone = $timezone ?? $summary->timezone ?? (string) config('app.timezone');

        $summary->forceFill(array_filter([
            'brand_id' => $brandId,
            'name' => $name,
            'slug' => $slug,
            'timezone' => $timezone,
            // Wall clock in the event's zone in, UTC instant out (ADR-0027).
            'starts_at' => $startsAt === null ? null : CarbonImmutable::parse($startsAt, $zone)->utc(),
            'ends_at' => $endsAt === null ? null : CarbonImmutable::parse($endsAt, $zone)->utc(),
        ], static fn (mixed $value): bool => $value !== null))->save();
    }
}
