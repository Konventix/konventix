<?php

declare(strict_types=1);

namespace Konventix\Competition\Standings\Calculators;

use Konventix\Competition\Brackets\Formats\GrandPrixGenerator;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Standings\MatchOutcome;
use Konventix\Competition\Standings\Placements;
use Konventix\Competition\Standings\RaceResult;
use Konventix\Competition\Standings\StandingEntry;
use Konventix\Competition\Standings\StandingsCalculator;
use Konventix\Competition\Standings\StandingsEntrant;

/**
 * The Grand Prix table (D-CMP-52, ADR-0097): every race's points summed.
 *
 * Ranked on, in this order and each only if the one before is level:
 *
 * 1. more points;
 * 2. more wins;
 * 3. count-back of the places — more second places, then third places …;
 * 4. the better place in the stage's last race;
 * 5. the organizers' ruling (`tie_order`, written by `DecideStageTie`).
 *
 * **There is no sixth rule, on purpose.** Two drivers that are still level
 * share a placement ("1224", like every other format) and the console marks
 * the tie; deciding it by entrant id was the finding of #646, where a
 * Leaderboard cut a field at 12/13 by a ULID nobody had chosen. The seed only
 * orders the rows for display.
 *
 * A fixed stage's rows carry their lobby's letter in `group`
 * (`settings['_lobbies']`, entrant => lobby, read from the matches including
 * the ones not yet raced); a reshuffled stage has no lobby to name. `wins` is
 * race wins, `losses` the races without one, `draws` stays 0.
 */
final class GrandPrixStandingsCalculator implements StandingsCalculator
{
    /** Places counted for the count-back: a lobby never holds more. */
    private const int DEPTH = GrandPrixSettings::MAX_LOBBY;

    public function key(): string
    {
        return 'grand_prix';
    }

    /**
     * @param  list<StandingsEntrant>  $entrants
     * @param  list<MatchOutcome>  $outcomes
     * @param  array<string, mixed>  $settings
     * @return list<StandingEntry>
     */
    public function calculate(array $entrants, array $outcomes, array $settings = []): array
    {
        $rules = GrandPrixSettings::ofStageSettings($settings);
        $lobbies = $rules->isFixed() && is_array($settings['_lobbies'] ?? null) ? $settings['_lobbies'] : [];

        /** @var array<string, array{points: int, wins: int, raced: int, places: array<int, int>, last: int}> $tally */
        $tally = [];

        foreach ($entrants as $entrant) {
            $tally[$entrant->id] = ['points' => 0, 'wins' => 0, 'raced' => 0, 'places' => array_fill(1, self::DEPTH, 0), 'last' => PHP_INT_MAX];
        }

        usort($outcomes, static fn (MatchOutcome $a, MatchOutcome $b): int => [$a->round, $a->position] <=> [$b->round, $b->position]);
        $lastRound = $outcomes === [] ? 0 : max(array_map(static fn (MatchOutcome $outcome): int => $outcome->round, $outcomes));

        foreach ($outcomes as $outcome) {
            $places = RaceResult::places($outcome->sides, $rules);
            $points = RaceResult::points($outcome->sides, $rules);
            $winner = RaceResult::winner($outcome->sides, $rules);

            foreach ($outcome->sides as $side) {
                if (! isset($tally[$side->entrantId])) {
                    // Not in the field any more (withdrawn): the table does not rank them.
                    continue;
                }

                $place = $places[$side->entrantId] ?? null;
                $row = &$tally[$side->entrantId];

                $row['points'] += $points[$side->entrantId] ?? 0;
                $row['raced']++;
                $row['wins'] += $winner === $side->entrantId ? 1 : 0;

                if ($place !== null && $place <= self::DEPTH) {
                    $row['places'][$place]++;
                }

                if ($outcome->round === $lastRound) {
                    $row['last'] = $place ?? PHP_INT_MAX - 1;
                }

                unset($row);
            }
        }

        $manual = array_flip($rules->tieOrder);
        $seeds = [];

        foreach ($entrants as $entrant) {
            $seeds[$entrant->id] = $entrant->seed ?? PHP_INT_MAX;
        }

        $ids = array_keys($tally);
        $order = fn (string $a, string $b): int => $this->compare($tally[$a], $tally[$b], $manual[$a] ?? PHP_INT_MAX, $manual[$b] ?? PHP_INT_MAX)
            ?: ($seeds[$a] <=> $seeds[$b])
            ?: strcmp($a, $b);

        usort($ids, $order);

        $placements = Placements::assign(
            $ids,
            fn (string $a, string $b): bool => $this->compare($tally[$a], $tally[$b], $manual[$a] ?? PHP_INT_MAX, $manual[$b] ?? PHP_INT_MAX) === 0,
        );

        $entries = [];

        foreach ($ids as $index => $id) {
            $row = $tally[$id];
            $lobby = $lobbies[$id] ?? null;

            $entries[] = new StandingEntry(
                entrantId: $id,
                placement: $placements[$index],
                wins: $row['wins'],
                losses: $row['raced'] - $row['wins'],
                draws: 0,
                points: $row['points'],
                tiebreaker: 0.0,
                group: is_int($lobby) ? GrandPrixGenerator::lobbyLabel($lobby) : null,
            );
        }

        return $entries;
    }

    /**
     * @param  array{points: int, wins: int, raced: int, places: array<int, int>, last: int}  $a
     * @param  array{points: int, wins: int, raced: int, places: array<int, int>, last: int}  $b
     * @return int negative when `$a` ranks ahead
     */
    private function compare(array $a, array $b, int $manualA, int $manualB): int
    {
        if ($a['points'] !== $b['points']) {
            return $b['points'] <=> $a['points'];
        }

        if ($a['wins'] !== $b['wins']) {
            return $b['wins'] <=> $a['wins'];
        }

        for ($place = 1; $place <= self::DEPTH; $place++) {
            if ($a['places'][$place] !== $b['places'][$place]) {
                return $b['places'][$place] <=> $a['places'][$place];
            }
        }

        if ($a['last'] !== $b['last']) {
            return $a['last'] <=> $b['last'];
        }

        return $manualA <=> $manualB;
    }
}
