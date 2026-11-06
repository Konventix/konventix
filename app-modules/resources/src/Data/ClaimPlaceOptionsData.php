<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * The places a claim may be placed on, and the ones it holds now (#279, #739).
 */
final class ClaimPlaceOptionsData extends Data
{
    /**
     * @param  list<PlaceOptionData>  $places  eligible and free
     * @param  list<CurrentPlaceData>  $current
     */
    public function __construct(
        #[DataCollectionOf(PlaceOptionData::class)]
        public readonly array $places,
        #[DataCollectionOf(CurrentPlaceData::class)]
        public readonly array $current,
    ) {}
}
