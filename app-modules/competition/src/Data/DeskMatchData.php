<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\MatchState;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One match on the desk's bracket (design §9).
 *
 * `bracket` and `round` together are the round the per-round "schedule all
 * at" acts on — double elimination numbers its winners' and losers' rounds
 * independently (D-CMP-21).
 */
#[TypeScript]
final class DeskMatchData extends Data
{
    /**
     * @param  array<int, DeskSideData>  $sides
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $bracket,
        public readonly int $round,
        public readonly int $position,
        public readonly MatchState $state,
        public readonly ?string $scheduledAt,
        public readonly bool $disputed,

        /** @var array<int, DeskSideData> in slot order */
        #[DataCollectionOf(DeskSideData::class)]
        public readonly array $sides,
        public readonly ?string $startedAt = null,
        /**
         * GameOps' session state for the badge (board design §8.4 point 3):
         * `live`, `unhealthy` or a failure reason; `no_server` for a match
         * past its time that GameOps has reported nothing on yet (C4,
         * `TournamentDesk::NO_SERVER`); null without GameOps.
         */
        public readonly ?string $sessionState = null,
        /**
         * Where the badge leads (RUN-17): GameOps' session list for this
         * match, which opens its session. Null without a badge.
         */
        public readonly ?string $sessionUrl = null,
        /**
         * The join password of the match's game server (#424, GameOps design
         * §9.5 "und in den Desk-Ansichten"), for holders of
         * `competition.record-results` only; null for everybody else, and
         * once the server is gone (`ClearMatchServer`).
         */
        public readonly ?string $serverPassword = null,
        /**
         * GameOps runs this match on a game server (`GameServerMatches`):
         * the desk offers "time it now" instead of "start" while it has no
         * time, because a server, not the desk, sets it live (#816).
         */
        public readonly bool $runsOnServer = false,
        /**
         * The way to the match's GameOps session (#818), for every match a
         * server runs, not only one with a badge: GameOps' session list for
         * this match, which opens its session. Null without GameOps.
         */
        public readonly ?string $gameOpsUrl = null,
    ) {}
}
