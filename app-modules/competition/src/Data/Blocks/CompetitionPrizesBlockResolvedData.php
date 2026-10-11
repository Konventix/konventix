<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Konventix\Competition\Data\PrizeData;
use Konventix\Platform\Data\SponsorDisplayData;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `competition/blocks/CompetitionPrizesBlock`: the
 * heading (falls back to the competition's name in the component), the
 * competition's name and page, its prize cards and — unless switched off —
 * its sponsors. Empty lists render nothing.
 */
#[TypeScript]
final class CompetitionPrizesBlockResolvedData extends Data
{
    /**
     * @param  list<PrizeData>  $prizes
     * @param  list<SponsorDisplayData>  $sponsors
     */
    public function __construct(
        public readonly ?string $heading,
        public readonly ?string $competitionName,
        public readonly ?string $competitionUrl,
        #[DataCollectionOf(PrizeData::class)]
        public readonly array $prizes,
        #[DataCollectionOf(SponsorDisplayData::class)]
        public readonly array $sponsors,
    ) {}
}
