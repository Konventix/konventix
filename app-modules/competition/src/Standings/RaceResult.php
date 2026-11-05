<?php

declare(strict_types=1);

namespace Konventix\Competition\Standings;

use Konventix\Competition\Data\GrandPrixSettings;

/**
 * What one finished race says, read through the stage's result unit
 * (D-CMP-53, ADR-0097). Pure, like the calculators.
 *
 * A slot's `score` is the place for a `placement` stage and the cup's points
 * for a `cup_points` stage; an empty score is a driver who did not start or
 * finish (DNS and DNF are one status, see the ADR), who ranks behind every
 * finisher and scores nothing.
 */
final class RaceResult
{
    /**
     * The place each driver finished in, standard competition ranking
     * ("1224"); null for a driver without a result.
     *
     * @param  list<MatchSide>  $sides
     * @return array<string, int|null> entrant ULID => place
     */
    public static function places(array $sides, GrandPrixSettings $rules): array
    {
        $ranked = [];

        foreach ($sides as $side) {
            if ($side->score !== null) {
                $ranked[$side->entrantId] = $side->score;
            }
        }

        // A place is better when lower; cup points are better when higher.
        $rules->scoresPlacements() ? asort($ranked) : arsort($ranked);

        $places = [];
        $previous = null;
        $place = 0;
        $index = 0;

        foreach ($ranked as $entrantId => $score) {
            $index++;

            if ($previous === null || $score !== $previous) {
                $place = $index;
            }

            $places[(string) $entrantId] = $place;
            $previous = $score;
        }

        foreach ($sides as $side) {
            $places[$side->entrantId] ??= null;
        }

        return $places;
    }

    /**
     * The points each driver takes from the race.
     *
     * @param  list<MatchSide>  $sides
     * @return array<string, int> entrant ULID => points
     */
    public static function points(array $sides, GrandPrixSettings $rules): array
    {
        if (! $rules->scoresPlacements()) {
            $points = [];

            foreach ($sides as $side) {
                $points[$side->entrantId] = max(0, $side->score ?? 0);
            }

            return $points;
        }

        return array_map(
            static fn (?int $place): int => $rules->pointsFor($place),
            self::places($sides, $rules),
        );
    }

    /**
     * The driver on place one, or null when nobody is alone there (a tie on
     * cup points, or an empty line).
     *
     * @param  list<MatchSide>  $sides
     */
    public static function winner(array $sides, GrandPrixSettings $rules): ?string
    {
        $first = array_keys(array_filter(self::places($sides, $rules), static fn (?int $place): bool => $place === 1));

        return count($first) === 1 ? (string) $first[0] : null;
    }
}
