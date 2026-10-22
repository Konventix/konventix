<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Konventix\Competition\Data\StageRowData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\Stage;

/**
 * What the competition editor shows about a competition `CompetitionsAdminQuery`
 * has already proven (ADR-0015 step 4, R27): its first stage, how many
 * entrants hold a slot, and its stage rows. Brand explicit, never through
 * the ambient scope (ADR-0029).
 */
final class CompetitionEditorReader
{
    public function firstStage(Competition $competition): ?Stage
    {
        /** @var Stage|null */
        return Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('sequence')
            ->first();
    }

    public function slotHolders(Competition $competition): int
    {
        return Entrant::countSlotHolders($competition->brand_id, (string) $competition->getKey());
    }

    /**
     * The start of each of these events as an ISO-8601 instant, from this
     * module's own copy of the event (`EventSummary`, ADR-0004), for the
     * form's signup-close suggestion (D-CMP-42). An event the projection has
     * not heard a start for is left out, and the form then suggests nothing.
     *
     * @param  list<string>  $eventIds
     * @return array<string, string> event ULID => instant
     */
    public function eventStarts(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $starts = [];

        foreach (EventSummary::withoutBrandScope()->whereIn('event_id', $eventIds)->get() as $summary) {
            $instant = $summary->startsAtInstant();

            if ($instant !== null) {
                $starts[$summary->event_id] = $instant->toIso8601String();
            }
        }

        return $starts;
    }

    /**
     * @return list<StageRowData>
     */
    public function stages(Competition $competition): array
    {
        return array_values(Stage::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('sequence')
            ->get()
            ->map(fn (Stage $stage): StageRowData => StageRowData::ofStage($stage))
            ->all());
    }
}
