<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Events;

/**
 * Something the board is computed from changed that no contract event
 * announces: a plan, a pause, a draw, a close (board design §6). **Internal**:
 * `RefreshBoard` forgets the event's cached board and pings the console.
 * Always dispatched after commit.
 */
final readonly class BoardInputChanged
{
    public function __construct(
        public string $brandId,
        public string $eventId,
    ) {}
}
