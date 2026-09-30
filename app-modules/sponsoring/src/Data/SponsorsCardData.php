<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The live hub card's props (event sponsors design §5 "Hub card"), spread
 * onto `sponsoring/hub/SponsorsCard` by the hub shell. Never empty: the
 * card withdraws itself instead (`Hub\SponsorsCard`).
 */
#[TypeScript]
final class SponsorsCardData extends Data
{
    /**
     * @param  list<PublicSponsorData>  $sponsors
     */
    public function __construct(
        #[DataCollectionOf(PublicSponsorData::class)]
        public readonly array $sponsors,
    ) {}
}
