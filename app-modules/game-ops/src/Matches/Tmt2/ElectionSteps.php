<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches\Tmt2;

use InvalidArgumentException;

/**
 * TMT2's `electionSteps` for a best-of and a map pool (spec §6.4, D-GOP-08).
 *
 * Competition owns the sporting rule — `best_of` on the stage, the pool on
 * the discipline — and this class only translates it. The scheme is the
 * usual CS2 veto: two opening bans (A, B) when at least two maps can go,
 * then `best_of − 1` picks alternating A, B with the other team choosing the
 * starting side, then the remaining bans alternating from A, and the last
 * map left as a knife-for-sides decider. With one map left the random pick
 * is not random at all. Team A is slot 1, the side the bracket lists first.
 *
 * Pure: no container, no I/O, so the table test can walk every size.
 */
final class ElectionSteps
{
    private const string TeamA = 'TEAM_A';

    private const string TeamB = 'TEAM_B';

    /**
     * @return list<array<string, mixed>>
     */
    public static function for(int $bestOf, int $poolSize): array
    {
        if ($bestOf < 1) {
            throw new InvalidArgumentException("best_of must be at least 1, {$bestOf} given.");
        }

        if ($poolSize < $bestOf) {
            throw new InvalidArgumentException("A pool of {$poolSize} maps cannot play a best of {$bestOf}.");
        }

        $bans = $poolSize - $bestOf;
        $steps = [];

        $openingBans = $bans >= 2 ? 2 : 0;

        for ($i = 0; $i < $openingBans; $i++) {
            $steps[] = self::ban(self::team($i));
        }

        for ($i = 0; $i < $bestOf - 1; $i++) {
            $steps[] = self::pick(self::team($i));
        }

        for ($i = 0; $i < $bans - $openingBans; $i++) {
            $steps[] = self::ban(self::team($i));
        }

        $steps[] = ['map' => ['mode' => 'RANDOM_PICK'], 'side' => ['mode' => 'KNIFE']];

        return $steps;
    }

    private static function team(int $turn): string
    {
        return $turn % 2 === 0 ? self::TeamA : self::TeamB;
    }

    /**
     * @return array{map: array{mode: string, who: string}}
     */
    private static function ban(string $who): array
    {
        return ['map' => ['mode' => 'BAN', 'who' => $who]];
    }

    /**
     * @return array{map: array{mode: string, who: string}, side: array{mode: string, who: string}}
     */
    private static function pick(string $who): array
    {
        return [
            'map' => ['mode' => 'PICK', 'who' => $who],
            'side' => ['mode' => 'PICK', 'who' => $who === self::TeamA ? self::TeamB : self::TeamA],
        ];
    }
}
