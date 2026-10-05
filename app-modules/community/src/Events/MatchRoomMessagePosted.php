<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

/**
 * A web line was posted in a match room (spec A3.4, A4.2) — for GameOps to
 * say in the server. One of the two domain events that carry message text
 * (with GameOps' `GameChatReceived`), on Telescope's ignore list; no
 * listener logs it. `authorHandle` is the ADR-0065 handle (never the real
 * name), `isStaff` is the room subject's `roleOf()` === `staff` (the relay
 * prints `[Orga]`). Game and system lines are never announced, so a line
 * that came from the game cannot go back. Dispatched after commit.
 */
final readonly class MatchRoomMessagePosted
{
    public function __construct(
        public string $matchId,
        public string $brandId,
        public string $roomId,
        public string $messageId,
        public string $authorHandle,
        public bool $isStaff,
        public string $body,
    ) {}
}
