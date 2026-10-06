<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * Somebody said something in a match's CS2 all-chat (spec A3.4, A4.1).
 *
 * One of the two domain events in the codebase that carry message text
 * (with Community's `MatchRoomMessagePosted`), so it is on Telescope's
 * ignore list (`config/telescope.php`) and no listener logs it. Carries the
 * in-game name (≤ 64) and the linked account when there is one — never the
 * SteamID. `saidAt` is TMT2's timestamp with microseconds; with
 * `sessionId` and the text it is what makes a redelivery recognisable.
 * Dispatched after commit.
 */
final readonly class GameChatReceived
{
    public function __construct(
        public string $matchId,
        public string $brandId,
        public string $sessionId,
        public ?string $userId,
        public string $playerName,
        public string $message,
        public string $saidAt,
    ) {}
}
