<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A parking spot or loading zone on the public venue page, with the links
 * that send a visitor to it on a map (D-EVT-18). The coordinates stay on the
 * server: `mapLinks` is all the page gets.
 */
#[TypeScript]
final class VenueAccessPlaceData extends Data
{
    public function __construct(
        public readonly string $label,
        public readonly ?string $address,
        public readonly ?MapLinksData $mapLinks,
    ) {}

    /**
     * @param  iterable<VenuePlaceData>  $places
     * @return list<self>
     */
    public static function ofPlaces(iterable $places): array
    {
        $rows = [];

        foreach ($places as $place) {
            $rows[] = new self(
                $place->label,
                $place->address,
                MapLinksData::ofPlace($place->label, $place->latitude, $place->longitude),
            );
        }

        return $rows;
    }
}
