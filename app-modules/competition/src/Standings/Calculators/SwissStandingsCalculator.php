<?php

declare(strict_types=1);

namespace Konventix\Competition\Standings\Calculators;

use Konventix\Competition\Standings\MatchOutcome;
use Konventix\Competition\Standings\Placements;
use Konventix\Competition\Standings\StandingEntry;
use Konventix\Competition\Standings\StandingsCalculator;
use Konventix\Competition\Standings\StandingsEntrant;

/**
 * Swiss: score first, **Buchholz** second.
 *
 * ## The tiebreaker, and why it is the one everyone uses
 *
 * In a Swiss event most entrants finish on the same score, so the score alone
 * ranks almost nobody. Buchholz (Bruno Buchholz, 1932) breaks the tie by
 * *strength of schedule*: an entrant's Buchholz is the sum of their opponents'
 * final scores. Two entrants on 4/5 are separated by who they had to beat to
 * get there, which is the only information a Swiss event actually contains —
 * it never pairs everyone against everyone, so a head-to-head table does not
 * exist to consult.
 *
 * It is computed from final scores, not scores at the time of pairing, so it
 * is only meaningful once the stage is complete. Mid-stage it is a running
 * estimate and moves as opponents keep playing; that is inherent to the
 * measure, not a defect here.
 *
 * ## Byes and the virtual opponent
 *
 * A bye scores a win against nobody. Counted naively, the entrant who took the
 * bye has one fewer opponent contributing to their Buchholz and is pushed down
 * the table for having been given a round off — punished for the organiser's
 * arithmetic. FIDE's answer is a **virtual opponent**: the bye contributes a
 * notional opponent score rather than nothing.
 *
 * Implemented here as the entrant's own score at the point of the bye, which
 * is the standard approximation. The absorbed engine had no such handling —
 * it summed real opponents only — so a bye there quietly cost a place. See
 * `SPEC.md`.
 *
 * ## Missed rounds of a late entrant (#793, D-CMP-64, D-CMP-68)
 *
 * An entrant who joined from round `e` (`_entry_rounds`) did not play rounds
 * `1 .. e-1`. Each of those scores the stage's `missed_round_points` (0, or
 * half a point as chess clubs do for a first-round absence) and is **not** a
 * win, so `wins` stays what was played and won. For Buchholz a missed round
 * is an unplayed round exactly like a bye: it contributes the entrant's own
 * score as the virtual opponent, so arriving late costs nobody a place in the
 * tiebreak on top of the points.
 *
 * ## Retired entrants (#793)
 *
 * A withdrawn or disqualified entrant is not ranked, but the games they
 * played, and the ones forfeited against them, still count for the entrants
 * who remain: the opponent's win stays a win, and the retired entrant's
 * final score is what their opponents' Buchholz sums.
 */
final class SwissStandingsCalculator implements StandingsCalculator
{
    public function key(): string
    {
        return 'swiss';
    }

    /**
     * @param  list<StandingsEntrant>  $entrants
     * @param  list<MatchOutcome>  $outcomes
     * @param  array<string, mixed>  $settings
     * @return list<StandingEntry>
     */
    public function calculate(array $entrants, array $outcomes, array $settings = []): array
    {
        $wins = [];
        $losses = [];
        $draws = [];
        $byes = [];
        $opponents = [];
        $seeds = [];
        $missed = [];

        $entryRounds = (array) ($settings['_entry_rounds'] ?? []);
        $missedPoints = (float) ($settings['missed_round_points'] ?? 0.0);

        $track = static function (string $id) use (&$wins, &$losses, &$draws, &$byes, &$opponents, &$missed, $entryRounds): void {
            $wins[$id] ??= 0;
            $losses[$id] ??= 0;
            $draws[$id] ??= 0;
            $byes[$id] ??= 0;
            $opponents[$id] ??= [];
            $missed[$id] ??= max(0, (int) ($entryRounds[$id] ?? 1) - 1);
        };

        foreach ($entrants as $entrant) {
            $track($entrant->id);
            $seeds[$entrant->id] = $entrant->seedOrLast();
        }

        $ranked = array_fill_keys(array_map(static fn (StandingsEntrant $e): string => $e->id, $entrants), true);

        foreach ($outcomes as $outcome) {
            if (! $outcome->isHeadToHead()) {
                // A one-sided match is a bye: a win, but no opponent to count.
                foreach ($outcome->entrantIds() as $id) {
                    if (isset($ranked[$id])) {
                        $wins[$id]++;
                        $byes[$id]++;
                    }
                }

                continue;
            }

            [$home, $away] = $outcome->sides;

            // Either side may have retired since: the game still stands for
            // the one who remains.
            $track($home->entrantId);
            $track($away->entrantId);

            $opponents[$home->entrantId][] = $away->entrantId;
            $opponents[$away->entrantId][] = $home->entrantId;

            if ($outcome->winnerEntrantId === null) {
                $draws[$home->entrantId]++;
                $draws[$away->entrantId]++;

                continue;
            }

            $wins[$outcome->winnerEntrantId]++;

            $loser = $outcome->loserEntrantId();

            if ($loser !== null) {
                $losses[$loser]++;
            }
        }

        // Score first, so Buchholz has something to sum.
        $score = [];

        foreach ($wins as $id => $count) {
            $score[$id] = (float) $count + ((float) $draws[$id] * 0.5) + ($missed[$id] * $missedPoints);
        }

        $rows = [];

        foreach ($entrants as $entrant) {
            $buchholz = 0.0;

            foreach ($opponents[$entrant->id] as $opponentId) {
                $buchholz += $score[$opponentId] ?? 0.0;
            }

            // The virtual opponent: a bye contributes the entrant's own score
            // rather than nothing. See the class docblock.
            $buchholz += ($byes[$entrant->id] + $missed[$entrant->id]) * $score[$entrant->id];

            $rows[] = [
                'entrant_id' => $entrant->id,
                'seed' => $seeds[$entrant->id],
                'wins' => $wins[$entrant->id],
                'losses' => $losses[$entrant->id],
                'draws' => $draws[$entrant->id],
                'score' => $score[$entrant->id],
                'buchholz' => $buchholz,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$b['score'], $b['buchholz'], $a['seed']]
            <=> [$a['score'], $a['buchholz'], $b['seed']]);

        $placements = Placements::assign(
            $rows,
            static fn (array $a, array $b): bool => $a['score'] === $b['score']
                && $a['buchholz'] === $b['buchholz'],
        );

        $entries = [];

        foreach ($rows as $index => $row) {
            $entries[] = new StandingEntry(
                entrantId: $row['entrant_id'],
                placement: $placements[$index],
                wins: $row['wins'],
                losses: $row['losses'],
                draws: $row['draws'],
                // Swiss scores in wins, so points and wins coincide unless the
                // stage allows draws — where a half point has nowhere to go in
                // an integer column. `tiebreaker` carries the exact score.
                points: (int) $row['score'],
                tiebreaker: $row['buchholz'],
                score: $row['score'],
            );
        }

        return $entries;
    }

    /**
     * The matchup keys a Swiss stage has already played, for `pairNextRound()`.
     *
     * @param  list<MatchOutcome>  $outcomes
     * @return list<string>
     */
    public static function playedMatchups(array $outcomes): array
    {
        $keys = [];

        foreach ($outcomes as $outcome) {
            if (! $outcome->isHeadToHead()) {
                continue;
            }

            [$home, $away] = $outcome->sides;

            $keys[] = $home->entrantId < $away->entrantId
                ? $home->entrantId.'|'.$away->entrantId
                : $away->entrantId.'|'.$home->entrantId;
        }

        return array_values(array_unique($keys));
    }
}
