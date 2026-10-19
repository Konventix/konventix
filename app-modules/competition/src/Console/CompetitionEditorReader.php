<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Konventix\Competition\Data\StageRowData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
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
