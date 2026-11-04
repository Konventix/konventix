<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The event as its public landing page shows it (`event.show`).
 *
 * `startsAt`/`endsAt` are the organizer's wall clock as the **instant** it is
 * in `timezone`, ISO 8601 with that zone's offset — `2026-11-20T18:00:00+01:00`
 * (ADR-0027's `startsAtInstant()`, ADR-0088). The page prints them on the
 * event's own clock, in the reader's language, through `formatEventRange()`
 * from `@/lib/datetime`; nothing is pre-formatted here, and `timezone` rides
 * along because the offset alone cannot say which zone the clock belongs to
 * (summer time, a later rule change).
 */
#[TypeScript]
final class PublicEventData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $description,
        /** The event's banner from the media library, null for none (#292). */
        public readonly ?string $bannerUrl,
        public readonly ?string $bannerAlt,
        public readonly string $state,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $timezone,
        /** The banner's `srcset` (`MediaLibrary::srcsetFor()`, #653); null renders the plain `bannerUrl`. */
        public readonly ?string $bannerSrcset = null,
    ) {}

    /**
     * @param  array{url: string, altText: string|null}|null  $banner
     */
    public static function forEvent(Event $event, ?array $banner, ?string $bannerSrcset = null): self
    {
        return new self(
            name: $event->name,
            description: $event->description,
            bannerUrl: $banner['url'] ?? null,
            bannerAlt: $banner['altText'] ?? null,
            state: $event->state->value,
            startsAt: $event->startsAtInstant()->toIso8601String(),
            endsAt: $event->endsAtInstant()->toIso8601String(),
            timezone: $event->timezone,
            bannerSrcset: $banner === null ? null : $bannerSrcset,
        );
    }
}
