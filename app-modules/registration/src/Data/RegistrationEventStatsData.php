<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One event's registration figures as the token API answers them (#738): the
 * same numbers the console's event dashboard card reads
 * (`Stats\EventRegistrationStats::forEvent()`), counts by status, the sales
 * curve and the per-type rows against capacity. No personal data.
 *
 * @phpstan-import-type TypeRow from \Konventix\Registration\Stats\EventRegistrationStats
 */
#[TypeScript]
final class RegistrationEventStatsData extends Data
{
    /**
     * @param  array<string, int>  $counts  registrations by status
     * @param  array{timezone: string, days: list<array{date: string, count: int, total: int}>}  $salesCurve
     * @param  list<TypeRow>  $types
     */
    public function __construct(
        public readonly ?string $brandId,
        #[LiteralTypeScriptType('Record<string, number>')]
        public readonly array $counts,
        #[LiteralTypeScriptType('{ timezone: string; days: { date: string; count: number; total: number }[] }')]
        public readonly array $salesCurve,
        #[LiteralTypeScriptType("{ id: string; name: string; sold: number; capacity: number | null; remaining: number | null; offer: 'offered' | 'not_yet' | 'ended' | 'link' | 'invite'; salesStart: string | null; editUrl: string; row: Konventix.Registration.Data.RowTicketFiguresData | null }[]")]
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
