<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Platform\Data\MediaItemData;
use Konventix\Platform\Data\SponsorChoiceData;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The editor's Prizes section (competition sponsors and prizes design §4):
 * the prizes in order, the brand's sponsors for the "Provided by" select
 * (empty where Sponsoring is off — the select is then hidden, R10), and the
 * brand's pictures for the media picker.
 */
#[TypeScript]
final class PrizesPanelData extends Data
{
    /**
     * @param  list<PrizeRowData>  $prizes
     * @param  list<SponsorChoiceData>  $sponsors
     * @param  list<MediaItemData>  $media
     */
    public function __construct(
        public readonly string $brandId,
        #[DataCollectionOf(PrizeRowData::class)]
        public readonly array $prizes,
        #[DataCollectionOf(SponsorChoiceData::class)]
        public readonly array $sponsors,
        #[DataCollectionOf(MediaItemData::class)]
        public readonly array $media,
    ) {}
}
