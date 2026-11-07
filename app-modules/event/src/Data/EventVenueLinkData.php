<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Venue;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A venue the event is held at, in the event form: with the flag that marks
 * the primary one.
 */
#[TypeScript]
final class EventVenueLinkData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $city,
        public readonly bool $isPrimary,
    ) {}

    /**
     * @param  iterable<Venue>  $venues  loaded through the `event_venues` pivot
     * @return list<self>
     */
    public static function ofVenues(iterable $venues): array
    {
        $rows = [];

        foreach ($venues as $venue) {
            $rows[] = new self(
                (string) $venue->getKey(),
                $venue->name,
                $venue->city,
                (bool) $venue->pivot?->getAttribute('is_primary'),
            );
        }

        return $rows;
    }
}
