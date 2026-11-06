<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Seeding\SignupField;

/**
 * What `advance_count` on a stage is: how many the **next** stage takes from
 * it (`AddStage`, board design §9.3). Shared by `AddStage` and `UpdateStage`
 * so that a stage added and a stage edited write the same number.
 */
trait HandsOnAdvanceCount
{
    /**
     * The number to write onto `$previous` for a stage that reads from it. A
     * Grand Prix that hands on k per lobby plus its fill-ups (D-CMP-55) fixes
     * the number itself, from the field it holds or will hold; anything else
     * takes what the organizer asked for.
     */
    private function advanceHandedOn(Stage $previous, ?int $requested): ?int
    {
        if ($this->advancesByRule($previous)) {
            $field = $this->fieldOf($previous);

            return $field > 0 ? $previous->grandPrixSettings()->advanceCount($field) : $requested;
        }

        return $requested;
    }

    /**
     * Whether the stage's own ruleset decides who advances out of it: a Grand
     * Prix with k per lobby or fill-ups (D-CMP-55).
     */
    private function advancesByRule(Stage $stage): bool
    {
        return $stage->isGrandPrix() && $stage->grandPrixSettings()->advancePerLobby + $stage->grandPrixSettings()->advanceFill > 0;
    }

    /**
     * How many drivers a stage holds or will hold: the field it was drawn
     * from, else what the stage before hands on, else everybody who can race.
     */
    private function fieldOf(Stage $stage): int
    {
        if ($stage->isGenerated()) {
            return count($stage->drawn_entrant_ids ?? []);
        }

        /** @var Stage|null $before */
        $before = $stage->entry_source === StageEntrySource::PreviousStage
            ? Stage::withoutBrandScope()
                ->where('brand_id', $stage->brand_id)
                ->where('competition_id', $stage->competition_id)
                ->where('sequence', '<', $stage->sequence)
                ->orderByDesc('sequence')
                ->first()
            : null;

        $handedOn = $before instanceof Stage ? $before->advance_count : null;

        return $handedOn ?? count(app(SignupField::class)->entrantIds($stage));
    }
}
