<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A session is no longer automated, or was reset (#423): the desk abandoned
 * it (`abandoned`), Competition retracted the match or it finished before
 * the session did (`cancelled`), or a session that failed on its map pool or
 * sides went back to `waiting` after a re-announcement (`reset`). Competition
 * clears the desk badge of whatever failure the session carried.
 *
 * Emitted after commit, once per session move, and only when the session
 * really moved: a terminal session announces nothing. Scalars only
 * (ADR-0004).
 */
final readonly class MatchSessionClosed
{
    public const string ABANDONED = 'abandoned';

    public const string CANCELLED = 'cancelled';

    public const string RESET = 'reset';

    public function __construct(
        public string $matchSessionId,
        public string $competitionMatchId,
        public string $brandId,
        public string $reason,
        public string $at,
    ) {}
}
