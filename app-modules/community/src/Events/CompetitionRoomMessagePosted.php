<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

/**
 * A web line was posted in a competition's chat room (#760, D-GOP-22): the
 * sibling of `MatchRoomMessagePosted`, for GameOps to say in the Minecraft
 * servers assigned to that competition. Carries message text, so it is on
 * Telescope's ignore list and no listener logs it. `authorHandle` is the
 * ADR-0065 handle (never the real name), `isStaff` is the room subject's
 * `roleOf()` === `staff`. Game and system lines are never announced, so a
 * line that came from a game cannot go back. Dispatched after commit.
 */
final readonly class CompetitionRoomMessagePosted
{
    public function __construct(
        public string $competitionId,
        public string $brandId,
        public string $roomId,
        public string $messageId,
        public string $authorHandle,
        public bool $isStaff,
        public string $body,
    ) {}
}
