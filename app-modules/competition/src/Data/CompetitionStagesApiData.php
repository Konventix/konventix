<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/** A competition's stages in play order (#666): the first is the competition's own. */
final class CompetitionStagesApiData extends Data
{
    /**
     * @param  array<int, StageApiData>  $stages
     */
    public function __construct(
        /** @var array<int, StageApiData> */
        #[DataCollectionOf(StageApiData::class)]
        public readonly array $stages,
    ) {}
}
