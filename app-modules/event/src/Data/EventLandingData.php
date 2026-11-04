<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The brand- and event-wide half of the public landing page: what nothing
 * about the viewer changes, so `EventLandingController::show()` caches it in
 * the event's scope for a minute. The slots (what a visitor can do here) stay
 * live and ride beside it as separate props.
 */
#[TypeScript]
final class EventLandingData extends Data
{
    /**
     * @param  array<int, PublicEventDayData>  $days
     * @param  array<int, PublicEventVenueData>  $venues
     */
    public function __construct(
        public readonly PublicEventData $event,
        /** @var array<int, PublicEventDayData> */
        #[DataCollectionOf(PublicEventDayData::class)]
        public readonly array $days,
        /** @var array<int, PublicEventVenueData> */
        #[DataCollectionOf(PublicEventVenueData::class)]
        public readonly array $venues,
    ) {}

    /**
     * @param  array{url: string, altText: string|null}|null  $banner
     * @param  array<string, array{url: string, altText?: string|null}|null>  $pictures  by media id
     */
    public static function forEvent(Event $event, ?array $banner, array $pictures, ?string $bannerSrcset = null): self
    {
        return new self(
            event: PublicEventData::forEvent($event, $banner, $bannerSrcset),
            days: array_values($event->days->map(PublicEventDayData::forDay(...))->all()),
            venues: array_values($event->venues->map(
                fn (Venue $venue): PublicEventVenueData => PublicEventVenueData::forVenue(
                    $venue,
                    $venue->primary_media_id === null ? null : ($pictures[$venue->primary_media_id] ?? null),
                ),
            )->all()),
        );
    }
}
