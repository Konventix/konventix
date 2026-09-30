<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data\Blocks;

use Konventix\Sponsoring\Data\PublicSponsorData;
use Konventix\Sponsoring\Enums\SponsorLogoSize;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `sponsoring/blocks/SponsorsBlock`: the active
 * sponsors of the stored list, in its order (D-SPO-04 for blocks). An empty
 * list renders nothing.
 */
#[TypeScript]
final class SponsorsBlockResolvedData extends Data
{
    /**
     * @param  list<PublicSponsorData>  $sponsors
     */
    public function __construct(
        public readonly ?string $heading,
        public readonly SponsorLogoSize $logoSize,
        #[DataCollectionOf(PublicSponsorData::class)]
        public readonly array $sponsors,
    ) {}
}
