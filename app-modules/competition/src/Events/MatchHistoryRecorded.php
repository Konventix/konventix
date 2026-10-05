<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * A row was appended to a match's timeline (spec A3.4, D-CHT-05) — one
 * event per `MatchHistoryEntry`, after commit. Community turns it into a
 * system line in the match room (idempotent on `entryId`).
 *
 * `params` carries **no** user, entrant or team ids, no names, no note and
 * no proof id: sides are slot positions (`side`, `winnerSide`,
 * `previousWinnerSide`), scores are keyed by position, times are ISO 8601.
 * The page resolves positions to the side names it already shows. `kind` is
 * a `MatchHistoryKind` value.
 */
final readonly class MatchHistoryRecorded
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public string $matchId,
        public string $competitionId,
        public string $brandId,
        public string $entryId,
        public string $kind,
        public array $params,
        public string $recordedAt,
    ) {}
}
