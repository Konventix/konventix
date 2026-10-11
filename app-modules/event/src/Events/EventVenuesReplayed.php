<?php

declare(strict_types=1);

namespace Konventix\Event\Events;

/**
 * The complete set of an event's venues, announced by a replay
 * (`EventStateAnnouncer`) right after the per-venue `VenueAssigned` events.
 * A read model that keeps one row per venue can drop every row of the event
 * that is not in `$venueIds` — the only way a replay can remove a venue whose
 * `VenueUnassigned` was missed (#452). Never fired by the editor.
 */
final readonly class EventVenuesReplayed
{
    /**
     * @param  list<string>  $venueIds
     */
    public function __construct(
        public string $eventId,
        public string $brandId,
        public array $venueIds,
    ) {}
}
