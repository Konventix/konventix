<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The competition board of one event (board design §5, §7): what the page
 * receives as a prop and the JSON endpoint returns on every refetch.
 * `version` is the build time in milliseconds; the page refetches when a
 * ping carries a newer one (§6).
 */
#[TypeScript]
final class BoardData extends Data
{
    /**
     * @param  list<BoardRowData>  $rows
     * @param  list<BoardPauseData>  $pauses
     * @param  list<BoardPersonData>  $lens
     * @param  list<BoardDemandBoxData>  $demand
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $brandId,
        public readonly string $eventName,
        public readonly ?string $timezone,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly string $now,
        public readonly int $version,
        public readonly int $boxMinutes,
        #[DataCollectionOf(BoardRowData::class)]
        public readonly array $rows,
        #[DataCollectionOf(BoardPauseData::class)]
        public readonly array $pauses,
        #[DataCollectionOf(BoardPersonData::class)]
        public readonly array $lens = [],
        #[DataCollectionOf(BoardDemandBoxData::class)]
        public readonly array $demand = [],
    ) {}
}
