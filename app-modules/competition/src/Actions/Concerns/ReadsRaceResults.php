<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Stage;

/**
 * What changes when a match is a Grand Prix race and not a duel (D-CMP-52,
 * D-CMP-53, ADR-0097): the winner is the driver on place one (or the single
 * leader on cup points), and the result line has to be a valid finishing order.
 *
 * One place for the question "is this a race?", asked by every path that reads
 * a score line — the report, the desk's record, a correction — so none of them
 * can go on judging n drivers by the highest score alone.
 */
trait ReadsRaceResults
{
    protected function raceRulesOf(CompetitionMatch $match): ?GrandPrixSettings
    {
        if ($match->stage_id === null) {
            return null;
        }

        /** @var Stage|null $stage */
        $stage = Stage::withoutBrandScope()->whereKey($match->stage_id)->first();

        return $stage?->isGrandPrix() === true ? $stage->grandPrixSettings() : null;
    }

    /**
     * A finishing order has places 1, 2, 3 … with no gap and no repeat; an
     * empty place is a driver who did not start or finish and ranks behind
     * all of them. A line without a single finisher is a mistake, not a race.
     * Cup points need no shape beyond the whole numbers the form already
     * demands.
     *
     * @param  array<int, int|null>  $scoresByPosition
     */
    protected function guardRaceLineIsValid(CompetitionMatch $match, array $scoresByPosition): void
    {
        $rules = $this->raceRulesOf($match);

        if ($rules === null || ! $rules->scoresPlacements()) {
            return;
        }

        $places = array_values(array_filter($scoresByPosition, static fn (?int $place): bool => $place !== null));
        sort($places);

        if ($places === [] || $places !== range(1, count($places))) {
            throw ResultSubmissionException::invalidRaceLine($match->id);
        }
    }
}
