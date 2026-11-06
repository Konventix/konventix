<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A venue of the brand the event form can add.
 */
#[TypeScript]
final class VenueOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $city,
    ) {}

    /**
     * @param  iterable<Venue>  $venues
     * @return list<self>
     */
    public static function ofVenues(iterable $venues): array
    {
        $rows = [];

        foreach ($venues as $venue) {
            $rows[] = new self((string) $venue->getKey(), $venue->name, $venue->city);
        }

        return $rows;
    }
}
