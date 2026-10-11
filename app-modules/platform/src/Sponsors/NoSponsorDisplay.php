<?php

declare(strict_types=1);

namespace Konventix\Platform\Sponsors;

use Carbon\CarbonInterface;

/**
 * The default binding (D-CSP-04): no Sponsoring, no sponsor to show or to
 * pick. Sponsoring binds the real answer in its own provider.
 */
final class NoSponsorDisplay implements SponsorDisplay
{
    public function choices(string $brandId): array
    {
        return [];
    }

    public function forIds(string $brandId, string $eventId, array $sponsorIds, CarbonInterface $now): array
    {
        return [];
    }

    public function forCompetitions(string $brandId, string $eventId, array $competitionIds, CarbonInterface $now): array
    {
        return array_fill_keys($competitionIds, []);
    }
}
