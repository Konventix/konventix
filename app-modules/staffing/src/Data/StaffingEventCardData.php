<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Konventix\Staffing\Models\EventSummary;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One event on the console's staffing overview: its teams and the published,
 * uncancelled shifts the query counted (`teams_count`, `shifts_count`).
 */
#[TypeScript]
final class StaffingEventCardData extends Data
{
    public function __construct(
        public readonly string $eventId,
        public readonly ?string $name,
        public readonly ?string $startsAt,
        public readonly ?string $brandName,
        public readonly int $teams,
        /** Published and not cancelled. */
        public readonly int $shifts,
    ) {}

    /**
     * @param  iterable<EventSummary>  $summaries
     * @param  array<string, string>  $brandNames  by brand id
     * @return list<self>
     */
    public static function ofSummaries(iterable $summaries, array $brandNames): array
    {
        $rows = [];

        foreach ($summaries as $summary) {
            $rows[] = new self(
                eventId: $summary->event_id,
                name: $summary->name,
                startsAt: $summary->starts_at?->toIso8601String(),
                brandName: $brandNames[$summary->brand_id] ?? null,
                teams: (int) $summary->getAttribute('teams_count'),
                shifts: (int) $summary->getAttribute('shifts_count'),
            );
        }

        return $rows;
    }
}
