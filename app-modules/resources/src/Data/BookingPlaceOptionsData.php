<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The places one seat may move to (#279, #739): eligible and free for its
 * claim, never its own place.
 */
final class BookingPlaceOptionsData extends Data
{
    /**
     * @param  list<PlaceOptionData>  $places
     */
    public function __construct(
        #[DataCollectionOf(PlaceOptionData::class)]
        public readonly array $places,
    ) {}
}
