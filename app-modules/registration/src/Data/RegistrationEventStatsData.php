<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;

/**
 * One event's registration figures as the token API answers them (#738): the
 * same numbers the console's event dashboard card reads
 * (`Stats\EventRegistrationStats::forEvent()`), counts by status, the sales
 * curve and the per-type rows against capacity. No personal data.
 *
 * @phpstan-import-type TypeRow from \Konventix\Registration\Stats\EventRegistrationStats
 */
final class RegistrationEventStatsData extends Data
{
    /**
     * @param  array<string, int>  $counts  registrations by status
     * @param  array{timezone: string, days: list<array{date: string, count: int, total: int}>}  $salesCurve
     * @param  list<TypeRow>  $types
     */
    public function __construct(
        public readonly ?string $brandId,
        public readonly array $counts,
        public readonly array $salesCurve,
        public readonly array $types,
    ) {}

    /**
     * @param  array{brandId: string|null, counts: array<string, int>, salesCurve: array{timezone: string, days: list<array{date: string, count: int, total: int}>}, types: list<TypeRow>}  $stats
     */
    public static function fromStats(array $stats): self
    {
        return new self($stats['brandId'], $stats['counts'], $stats['salesCurve'], $stats['types']);
    }
}
