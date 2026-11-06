<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The venue's own fields on its public page. "Open in maps" is a set of plain
 * links the visitor chooses from (D-EVT-18), no embed and no map dependency.
 * The entrance is what a visitor wants to be sent to; the building's own
 * coordinates stand in when nobody has pinned the door yet.
 */
#[TypeScript]
final class VenuePageData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $addressLine1,
        public readonly ?string $addressLine2,
        public readonly string $postalCode,
        public readonly string $city,
        public readonly string $countryCode,
        public readonly ?string $accessNotes,
        public readonly ?string $publicTransport,
        public readonly ?string $seatPlanReference,
        public readonly ?MapLinksData $mapLinks,
    ) {}

    public static function ofVenue(Venue $venue): self
    {
        return new self(
            name: $venue->name,
            description: $venue->description,
            addressLine1: $venue->address_line1,
            addressLine2: $venue->address_line2,
            postalCode: $venue->postal_code,
            city: $venue->city,
            countryCode: $venue->country_code,
            accessNotes: $venue->access_notes,
            publicTransport: $venue->public_transport,
            seatPlanReference: $venue->seat_plan_reference,
            mapLinks: MapLinksData::ofPlace(
                $venue->name,
                $venue->entry_latitude ?? $venue->latitude,
                $venue->entry_longitude ?? $venue->longitude,
            ),
        );
    }
}
