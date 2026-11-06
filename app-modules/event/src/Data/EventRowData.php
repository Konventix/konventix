<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's events list. `startsAt` is the instant the wall
 * clock is in the event's zone, ISO 8601 with its offset (ADR-0027,
 * ADR-0088): the table words it.
 */
#[TypeScript]
final class EventRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly string $state,
        public readonly string $startsAt,
        public readonly string $timezone,
    ) {}

    public static function ofEvent(Event $event): self
    {
        return new self(
            id: (string) $event->getKey(),
            name: $event->name,
            slug: $event->slug,
            state: $event->state->value,
            startsAt: $event->startsAtInstant()->toIso8601String(),
            timezone: $event->timezone,
        );
    }
}
