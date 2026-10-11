<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One competition on the hub's "Prizes" card: its name, its page (empty
 * when this module does not know the event's slug yet) and its prizes.
 */
#[TypeScript]
final class PrizesCardCompetitionData extends Data
{
    /**
     * @param  list<PrizeData>  $prizes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        #[DataCollectionOf(PrizeData::class)]
        public readonly array $prizes,
    ) {}
}
