<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Data;

/**
 * An event as the token API answers it (#750). The instants are ISO 8601 with
 * the event zone's offset beside `timezone` (ADR-0027, ADR-0088); a client that
 * writes an event sends the wall clock in that zone (`EventData`).
 */
final class EventApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $timezone,
        public readonly string $state,
        public readonly string $visibility,
        public readonly ?string $publishedAt,
        public readonly ?string $concludedAt,
        public readonly ?string $primaryVenue,
        public readonly string $reentryPolicy,
        public readonly string $attendeeListVisibility,
        public readonly bool $seatNamesPublic,
        public readonly bool $seatNamesAttendees,
        public readonly ?string $legacySlug,
        public readonly ?string $bannerMediaId,
        public readonly ?string $ticketImageMediaId,
        public readonly ?string $predecessorEventId,
    ) {}

    public static function ofModel(Event $event): self
    {
        return new self(
            id: (string) $event->getKey(),
            slug: $event->slug,
            name: $event->name,
            description: $event->description,
            startsAt: $event->startsAtInstant()->toIso8601String(),
            endsAt: $event->endsAtInstant()->toIso8601String(),
            timezone: $event->timezone,
            state: $event->state->value,
            visibility: $event->visibility->value,
            publishedAt: $event->published_at?->toIso8601ZuluString(),
            concludedAt: $event->concluded_at?->toIso8601ZuluString(),
            primaryVenue: $event->primaryVenue()?->slug,
            reentryPolicy: $event->reentry_policy->value,
            attendeeListVisibility: $event->attendee_list_visibility->value,
            seatNamesPublic: (bool) $event->seat_names_public,
            seatNamesAttendees: (bool) $event->seat_names_attendees,
            legacySlug: $event->legacy_slug,
            bannerMediaId: $event->banner_media_id,
            ticketImageMediaId: $event->ticket_image_media_id,
            predecessorEventId: $event->predecessor_event_id,
        );
    }
}
