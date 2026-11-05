<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Illuminate\Support\Collection;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\LaravelData\Data;

/**
 * An event's or a competition's sponsor selection as the token API answers
 * it, shaped like the console page (#664): the chosen ids in display order
 * (what `PUT` replaces) and the brand's sponsors to choose from, so a person
 * who may only select, not maintain, can still find the ids.
 */
final class SponsorSelectionData extends Data
{
    /**
     * @param  list<string>  $sponsorIds
     * @param  list<SponsorOptionData>  $sponsors
     */
    public function __construct(
        public readonly array $sponsorIds,
        public readonly array $sponsors,
    ) {}

    /**
     * @param  list<string>  $selectedIds
     * @param  Collection<int, Sponsor>  $brandSponsors
     */
    public static function of(array $selectedIds, Collection $brandSponsors, MediaLibrary $library): self
    {
        return new self(
            $selectedIds,
            array_values($brandSponsors->map(fn (Sponsor $sponsor): SponsorOptionData => SponsorOptionData::ofModel($sponsor, $library))->all()),
        );
    }
}
