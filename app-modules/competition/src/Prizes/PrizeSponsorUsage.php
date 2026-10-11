<?php

declare(strict_types=1);

namespace Konventix\Competition\Prizes;

use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Platform\Sponsors\SponsorUsageCounter;

/**
 * How many of a brand's prizes name a sponsor (competition sponsors and
 * prizes design D-CSP-08): Sponsoring refuses to delete a sponsor while
 * this is above zero, asking through Platform's `SponsorUsage` and never
 * reading `competition_prizes` itself. Any host: the brand is pinned.
 */
final class PrizeSponsorUsage implements SponsorUsageCounter
{
    public function label(): string
    {
        return '{1} Named by :count prize|[0,*] Named by :count prizes';
    }

    public function count(string $brandId, string $sponsorId): int
    {
        return CompetitionPrize::withoutBrandScope()
            ->forBrand($brandId)
            ->where('sponsor_id', $sponsorId)
            ->count();
    }
}
