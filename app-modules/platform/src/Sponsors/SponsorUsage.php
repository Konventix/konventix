<?php

declare(strict_types=1);

namespace Konventix\Platform\Sponsors;

use Konventix\Platform\Data\SponsorUsageLineData;

/**
 * Every module's count of records naming a sponsor (D-CSP-08), asked by
 * Sponsoring before it deletes one. With no counter tagged the answer is
 * zero. Bound `scoped()` like `Audience\EventAudience`, so a counter's own
 * state never outlives the request on an Octane worker.
 */
final class SponsorUsage
{
    public const string TAG = 'konventix.sponsor-usage';

    /**
     * @param  iterable<SponsorUsageCounter>  $counters
     */
    public function __construct(private readonly iterable $counters) {}

    /**
     * @return list<SponsorUsageLineData>
     */
    public function lines(string $brandId, string $sponsorId): array
    {
        $lines = [];

        foreach ($this->counters as $counter) {
            $lines[] = new SponsorUsageLineData(label: $counter->label(), count: $counter->count($brandId, $sponsorId));
        }

        return $lines;
    }

    public function total(string $brandId, string $sponsorId): int
    {
        return array_sum(array_map(
            static fn (SponsorUsageLineData $line): int => $line->count,
            $this->lines($brandId, $sponsorId),
        ));
    }
}
