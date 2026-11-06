<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The event as the console dashboard's header shows it. The instants are ISO
 * 8601 with the event zone's offset, worded in the browser on the event's own
 * clock (ADR-0027, ADR-0088).
 */
#[TypeScript]
final class EventHeaderData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $state,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $timezone,
    ) {}

    public static function ofEvent(Event $event): self
    {
        return new self(
            id: (string) $event->getKey(),
            name: $event->name,
            state: $event->state->value,
            startsAt: $event->startsAtInstant()->toIso8601String(),
            endsAt: $event->endsAtInstant()->toIso8601String(),
            timezone: $event->timezone,
        );
    }
}
