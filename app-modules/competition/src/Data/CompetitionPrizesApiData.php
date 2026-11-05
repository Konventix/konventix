<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A competition's prizes as the token API answers them (#666): the whole list
 * in display order, the shape `CompetitionPrizesInput` takes back.
 */
final class CompetitionPrizesApiData extends Data
{
    /**
     * @param  array<int, PrizeRowData>  $prizes
     */
    public function __construct(
        /** @var array<int, PrizeRowData> */
        #[DataCollectionOf(PrizeRowData::class)]
        public readonly array $prizes,
    ) {}
}
