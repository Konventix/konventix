<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the brand's public event list (`event.index`). The times are
 * ISO 8601 with the offset of the event's own `timezone`, exactly as on
 * `PublicEventData`: the browser words them, the server never does.
 */
#[TypeScript]
final class PublicEventSummaryData extends Data
{
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $state,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $timezone,
        /** The city of the primary venue, null for an online-only event. */
        public readonly ?string $venue,
    ) {}

    public static function forEvent(Event $event): self
    {
        $primary = $event->primaryVenue() ?? $event->venues->first();

        return new self(
            slug: $event->slug,
            name: $event->name,
            description: $event->description,
            state: $event->state->value,
            startsAt: $event->startsAtInstant()->toIso8601String(),
            endsAt: $event->endsAtInstant()->toIso8601String(),
            timezone: $event->timezone,
            venue: $primary?->city,
        );
    }
}
