<?php

declare(strict_types=1);

namespace Konventix\Event\Data\Blocks;

use Konventix\Event\Models\Event;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props for the `event-hero` block's Vue component.
 *
 * `startsAt`/`endsAt` are the organizer's wall clock (ADR-0027) as the
 * instants it is in `timezone`: ISO 8601 with that zone's offset
 * (`startsAtInstant()`, ADR-0088). The block prints them on the event's own
 * clock, in the reader's language, through `formatEventRange()` — it never
 * parses the digits itself, and nothing is formatted here.
 *
 * `slug` is the event's public landing slug, set only when the event
 * `isVisibleOnLanding()` — the hero becomes a link to the landing page then.
 * A draft's slug would 404 there (`EventLandingController`), so it stays
 * null and the hero renders as a plain section.
 *
 * `bannerUrl`/`bannerAlt` are the event's banner (#292), resolved through the
 * media library like the landing page does: null when the event has none or
 * the picture was deleted, and the hero stays a plain card then.
 *
 * `capacityPercent` (D-EVT-16, #623) is the share of seats taken as a whole
 * percent, rounded down and capped at 100 (so 100 means sold out): set only
 * when the block's "Show capacity" switch is on and Registration has figures
 * for the event, null otherwise — and the hero draws no bar then.
 */
#[TypeScript]
final class EventHeroResolvedData extends Data
{
    public function __construct(
        public readonly bool $found,
        public readonly ?string $name,
        public readonly ?string $startsAt,
        public readonly ?string $endsAt,
        public readonly ?string $timezone,
        public readonly ?string $venueCity,
        public readonly ?string $slug,
        public readonly ?string $bannerUrl = null,
        public readonly ?string $bannerAlt = null,
        public readonly ?int $capacityPercent = null,
        /** The banner's `srcset` (`MediaLibrary::srcsetFor()`, #653); null renders the plain `bannerUrl`. */
        public readonly ?string $bannerSrcset = null,
    ) {}

    /**
     * `$event` is null when the stored ULID no longer resolves — deleted, or
     * (thanks to `BelongsToBrand`'s global scope on the lookup) belonging to
     * a different brand. Either way this renders a graceful "not found"
     * shape instead of throwing and failing the whole page.
     */
    /**
     * @param  array{url: string, altText: string|null}|null  $banner
     */
    public static function forEvent(?Event $event, ?array $banner = null, ?int $capacityPercent = null, ?string $bannerSrcset = null): self
    {
        if ($event === null) {
            return new self(
                found: false,
                name: null,
                startsAt: null,
                endsAt: null,
                timezone: null,
                venueCity: null,
                slug: null,
            );
        }

        return new self(
            found: true,
            name: $event->name,
            startsAt: $event->startsAtInstant()->toIso8601String(),
            endsAt: $event->endsAtInstant()->toIso8601String(),
            timezone: $event->timezone,
            venueCity: $event->primaryVenue()?->city,
            slug: $event->isVisibleOnLanding() ? $event->slug : null,
            bannerUrl: $banner['url'] ?? null,
            bannerAlt: $banner['altText'] ?? null,
            capacityPercent: $capacityPercent,
            bannerSrcset: $banner === null ? null : $bannerSrcset,
        );
    }
}
