<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Pagination\LengthAwarePaginator;
use Konventix\Competition\Data\CompetitionRowData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;

/**
 * The competition list's rows (design §9) for a page of competitions that
 * `CompetitionsAdminQuery` has already read (ADR-0015 step 4, R27): entrant
 * counts, the first stage's format and the discipline names, one grouped
 * query each — `withCount()` would re-apply `BrandScope` on the counted
 * model and read zero on the admin host (.ai/rules/app-modules-src.md).
 */
final class CompetitionListReader
{
    /**
     * @param  LengthAwarePaginator<int, Competition>  $competitions
     * @param  array<string, string>  $eventNames  event ULID => name
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function rows(LengthAwarePaginator $competitions, array $eventNames): LengthAwarePaginator
    {
        $ids = $competitions->getCollection()->pluck('id');

        $entrantCounts = Entrant::withoutBrandScope()
            ->selectRaw('competition_id, count(*) as aggregate')
            ->whereIn('competition_id', $ids)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->groupBy('competition_id')
            ->pluck('aggregate', 'competition_id');

        $formats = Stage::withoutBrandScope()
            ->whereIn('competition_id', $ids)
            ->orderBy('sequence')
            ->get(['competition_id', 'format'])
            ->groupBy('competition_id')
            ->map(fn ($stages): string => (string) $stages->first()->format);

        $disciplineNames = Discipline::withoutBrandScope()
            ->whereIn('id', $competitions->getCollection()->pluck('discipline_id')->unique())
            ->pluck('name', 'id');

        /** @var LengthAwarePaginator<int, array<string, mixed>> $rows */
        $rows = $competitions->through(function (Competition $competition) use ($entrantCounts, $formats, $disciplineNames, $eventNames): array {
            [$nextStatus, $nextLabel] = CompetitionTransitions::next($competition->status);

            return (new CompetitionRowData(
                id: (string) $competition->getKey(),
                name: $competition->name,
                slug: $competition->slug,
                status: $competition->status,
                eventName: $eventNames[$competition->event_id] ?? $competition->event_id,
                disciplineName: $disciplineNames[$competition->discipline_id] ?? $competition->discipline_id,
                stageFormat: $formats[$competition->getKey()] ?? '—',
                entrants: (int) ($entrantCounts[$competition->getKey()] ?? 0),
                maxEntrants: $competition->max_entrants,
                startsAt: $competition->starts_at?->toIso8601String(),
                nextStatus: $nextStatus,
                nextLabel: $nextLabel,
            ))->toArray();
        });

        return $rows;
    }
}
