<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Konventix\Platform\Blocks\BlockReferences;
use Konventix\Platform\Data\SponsorUsageLineData;
use Konventix\Platform\Sponsors\SponsorUsage;
use Konventix\Sponsoring\Blocks\SponsorHeroBlock;
use Konventix\Sponsoring\Blocks\SponsorsBlock;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Who still uses a sponsor (event sponsors design D-SPO-05): the console
 * list's "chosen by N events", the edit page's explanation, and the delete
 * guard all ask here, so the three cannot disagree. Page blocks are
 * counted through Platform's `BlockReferences`, other modules' records —
 * competition prizes — through Platform's `SponsorUsage` (D-CSP-08).
 *
 * Console-side: every query escapes `BrandScope` (the admin host has no
 * brand) and pins the sponsor's own brand or ids instead.
 */
final class SponsorReferences
{
    public function __construct(
        private readonly BlockReferences $blocks,
        private readonly SponsorUsage $usage,
    ) {}

    /**
     * How many events chose each of `$sponsorIds`; absent ids chose none.
     *
     * @param  list<string>  $sponsorIds
     * @return array<string, int>
     */
    public function eventCounts(array $sponsorIds): array
    {
        if ($sponsorIds === []) {
            return [];
        }

        /** @var array<string, int> $counts */
        $counts = EventSponsor::withoutBrandScope()
            ->whereIn('sponsor_id', $sponsorIds)
            ->selectRaw('sponsor_id, count(*) as aggregate')
            ->groupBy('sponsor_id')
            ->pluck('aggregate', 'sponsor_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        return $counts;
    }

    public function eventCount(Sponsor $sponsor): int
    {
        return EventSponsor::withoutBrandScope()
            ->forBrand($sponsor->brand_id)
            ->where('sponsor_id', $sponsor->getKey())
            ->count();
    }

    /**
     * How many of the brand's pages show the sponsor in a "Sponsors" or
     * "Sponsor Hero" block, asked of Platform, which owns the pages.
     */
    public function pageCount(Sponsor $sponsor): int
    {
        return count($this->blocks->pagesReferencing(
            $sponsor->brand_id,
            [SponsorsBlock::KEY, SponsorHeroBlock::KEY],
            (string) $sponsor->getKey(),
        ));
    }

    /** How many competitions chose the sponsor (D-CSP-08). */
    public function competitionCount(Sponsor $sponsor): int
    {
        return CompetitionSponsor::withoutBrandScope()
            ->forBrand($sponsor->brand_id)
            ->where('sponsor_id', $sponsor->getKey())
            ->count();
    }

    /**
     * What other modules count against the sponsor — prizes today —, one
     * line per counter, asked of Platform (D-CSP-08).
     *
     * @return list<SponsorUsageLineData>
     */
    public function usages(Sponsor $sponsor): array
    {
        return $this->usage->lines($sponsor->brand_id, (string) $sponsor->getKey());
    }

    public function isReferenced(Sponsor $sponsor): bool
    {
        return $this->eventCount($sponsor) > 0
            || $this->competitionCount($sponsor) > 0
            || $this->usage->total($sponsor->brand_id, (string) $sponsor->getKey()) > 0
            || $this->pageCount($sponsor) > 0;
    }
}
