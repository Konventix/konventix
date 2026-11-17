<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the stage's table (design §7.2, §9 "the bracket or table").
 *
 * A leaderboard ranks on a decimal that none of wins, losses, draws or points
 * can hold, so its aggregate travels in `tiebreaker` — the column
 * `LeaderboardStandingsCalculator` writes it to.
 */
#[TypeScript]
final class DeskStandingData extends Data
{
    public function __construct(
        public readonly string $entrantId,
        public readonly string $teamName,
        public readonly ?string $group,
        public readonly ?int $placement,
        public readonly int $wins,
        public readonly int $losses,
        public readonly int $draws,
        public readonly int $points,
        public readonly ?float $tiebreaker,
        /** Grand Prix only (D-CMP-55): `advances`, `filler` (a fill-up) or `tie` (level across the cut), else null. */
        public readonly ?string $advance = null,
        /** A Swiss table's exact score, half points included (#793); null elsewhere, where `points` is the whole story. */
        public readonly ?float $score = null,
        /** A Swiss late entrant: the round they first played in (#793); null for everybody drawn with the stage. */
        public readonly ?int $joinedRound = null,
    ) {}
}
