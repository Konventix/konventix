<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Events;

/**
 * A match was started (board design §4.4, §6). **Internal**, not a contract
 * event: only `RefreshBoard` listens. GameOps' own `MatchSessionLive` is
 * the contract in the other direction (§8.4).
 */
final readonly class MatchStarted
{
    public function __construct(
        public string $matchId,
        public string $competitionId,
        public string $eventId,
        public string $brandId,
        public string $startedAt,
    ) {}
}
