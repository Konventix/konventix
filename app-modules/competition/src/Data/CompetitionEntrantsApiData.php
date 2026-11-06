<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/** A competition's entries, oldest first (#687). */
final class CompetitionEntrantsApiData extends Data
{
    /**
     * @param  array<int, CompetitionEntrantApiData>  $entrants
     */
    public function __construct(
        /** @var array<int, CompetitionEntrantApiData> */
        #[DataCollectionOf(CompetitionEntrantApiData::class)]
        public readonly array $entrants,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $rows  `EntrantsPageReader::props()['entrants']`
     */
    public static function ofRows(array $rows): self
    {
        return new self(array_map(CompetitionEntrantApiData::ofRow(...), $rows));
    }
}
