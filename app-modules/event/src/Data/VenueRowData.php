<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's venue list: the id, then exactly what
 * `VenueData` carries (ADR-0009), so the list and the edit form read the
 * same fields. `VenueData` itself is the form's input and validates; this
 * is its read-only twin.
 */
#[TypeScript]
final class VenueRowData extends Data
{
    /**
     * @param  array<int, OpeningPeriodData>  $openingTimes
     * @param  array<int, VenuePlaceData>  $parkingSpots
     * @param  array<int, VenuePlaceData>  $loadingZones
     * @param  list<string>  $imageMediaIds
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $addressLine1,
        public readonly ?string $addressLine2,
        public readonly string $postalCode,
        public readonly string $city,
        public readonly string $countryCode,
        public readonly ?float $latitude,
        public readonly ?float $longitude,
        public readonly ?string $accessNotes,
        #[DataCollectionOf(OpeningPeriodData::class)]
        public readonly array $openingTimes,
        public readonly ?string $slug,
        public readonly ?string $description,
        public readonly ?float $entryLatitude,
        public readonly ?float $entryLongitude,
        public readonly ?string $seatPlanReference,
        public readonly ?string $publicTransport,
        #[DataCollectionOf(VenuePlaceData::class)]
        public readonly array $parkingSpots,
        #[DataCollectionOf(VenuePlaceData::class)]
        public readonly array $loadingZones,
        public readonly array $imageMediaIds,
        public readonly ?string $primaryMediaId,
    ) {}

    public static function ofModel(Venue $venue): self
    {
        $form = VenueData::fromModel($venue);

        return new self(
            id: $venue->getKey(),
            name: $form->name,
            addressLine1: $form->addressLine1,
            addressLine2: $form->addressLine2,
            postalCode: $form->postalCode,
            city: $form->city,
            countryCode: $form->countryCode,
            latitude: $form->latitude,
            longitude: $form->longitude,
            accessNotes: $form->accessNotes,
            openingTimes: $form->openingTimes,
            slug: $form->slug,
            description: $form->description,
            entryLatitude: $form->entryLatitude,
            entryLongitude: $form->entryLongitude,
            seatPlanReference: $form->seatPlanReference,
            publicTransport: $form->publicTransport,
            parkingSpots: $form->parkingSpots,
            loadingZones: $form->loadingZones,
            imageMediaIds: $form->imageMediaIds,
            primaryMediaId: $form->primaryMediaId,
        );
    }
}
