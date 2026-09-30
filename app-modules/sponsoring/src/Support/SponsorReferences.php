<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Who still uses a sponsor (event sponsors design D-SPO-05): the console
 * list's "chosen by N events", the edit page's explanation, and the delete
 * guard all ask here, so the three cannot disagree. Page-block references
 * join this check once blocks can point at sponsors.
 *
 * Console-side: every query escapes `BrandScope` (the admin host has no
 * brand) and pins the sponsor's own brand or ids instead.
 */
final class SponsorReferences
{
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

    public function isReferenced(Sponsor $sponsor): bool
    {
        return $this->eventCount($sponsor) > 0;
    }
}
