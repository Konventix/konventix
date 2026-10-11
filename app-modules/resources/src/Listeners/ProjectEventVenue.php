<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Illuminate\Support\Str;
use Konventix\Event\Events\EventVenuesReplayed;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Events\VenueUnassigned;
use Konventix\Event\Events\VenueUpdated;
use Konventix\Resources\Models\ResourceEventVenue;

/**
 * Keeps Resources' copy of an event's venues (ADR-0004; #378), so the plan
 * dialog offers the event's own venues and nothing else. Ungated, like the
 * window projection: a brand that switches Resources on later finds the
 * rows standing.
 *
 * `AssignVenue` demotes the previous primary silently, so a primary
 * assignment clears the flag on the event's other rows. Idempotent: the
 * replay re-emits every venue and converges on the same rows.
 */
final class ProjectEventVenue
{
    public function handleAssigned(VenueAssigned $event): void
    {
        if ($event->isPrimary) {
            ResourceEventVenue::withoutBrandScope()
                ->where('brand_id', $event->brandId)
                ->where('event_id', $event->eventId)
                ->where('venue_id', '!=', $event->venueId)
                ->update(['is_primary' => false]);
        }

        // A raw upsert bypasses HasUlids and BelongsToBrand's creating hook.
        ResourceEventVenue::withoutBrandScope()->upsert(
            [[
                'id' => (string) Str::ulid(),
                'brand_id' => $event->brandId,
                'event_id' => $event->eventId,
                'venue_id' => $event->venueId,
                'name' => $event->name,
                'city' => $event->city,
                'is_primary' => $event->isPrimary,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['brand_id', 'event_id', 'venue_id'],
            ['name', 'city', 'is_primary', 'updated_at'],
        );
    }

    public function handleUnassigned(VenueUnassigned $event): void
    {
        ResourceEventVenue::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->where('venue_id', $event->venueId)
            ->delete();
    }

    /**
     * A replay's closing marker (#452): the event's rows for venues the
     * replay did not just re-emit are stale (a missed `VenueUnassigned`).
     * Only this event's rows; other events are untouched.
     */
    public function handleReplayed(EventVenuesReplayed $event): void
    {
        ResourceEventVenue::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('event_id', $event->eventId)
            ->whereNotIn('venue_id', $event->venueIds)
            ->delete();
    }

    /**
     * Carries no event id (a venue can serve many events): patches every
     * row of the venue.
     */
    public function handleUpdated(VenueUpdated $event): void
    {
        ResourceEventVenue::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('venue_id', $event->venueId)
            ->update(['name' => $event->name, 'city' => $event->city]);
    }
}
