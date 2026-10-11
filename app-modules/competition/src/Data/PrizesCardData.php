<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The hub's "Prizes" card props (competition sponsors and prizes design §5),
 * spread onto `competition/hub/PrizesCard` by the hub shell. Never empty:
 * the card withdraws itself instead (`Hub\PrizesCard`).
 */
#[TypeScript]
final class PrizesCardData extends Data
{
    /**
     * @param  list<PrizesCardCompetitionData>  $competitions
     */
    public function __construct(
        #[DataCollectionOf(PrizesCardCompetitionData::class)]
        public readonly array $competitions,
    ) {}
}
