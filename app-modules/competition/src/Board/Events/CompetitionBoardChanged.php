<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Konventix\Competition\Board\Broadcasting\BoardChannel;

/**
 * "The board of this event changed" (board design §6): a version and
 * nothing else — the page refetches the JSON endpoint when it sees a
 * version newer than its own. Broadcast synchronously by `RefreshBoard`;
 * a failed broadcast is reported and swallowed there, and the page's poll
 * catches up (ruling 9).
 */
final readonly class CompetitionBoardChanged implements ShouldBroadcastNow
{
    public function __construct(
        public string $eventId,
        public int $version,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(BoardChannel::nameFor($this->eventId));
    }

    public function broadcastAs(): string
    {
        return 'competition.board.changed';
    }

    /**
     * @return array{version: int}
     */
    public function broadcastWith(): array
    {
        return ['version' => $this->version];
    }
}
