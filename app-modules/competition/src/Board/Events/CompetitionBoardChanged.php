<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Konventix\Competition\Board\Broadcasting\BoardChannel;

/**
 * "The board of this event changed" (board design §6): a version and
 * nothing else — the page refetches the JSON endpoint when it sees a
 * version newer than its own.
 *
 * Dormant since ruling P6 (dated 2026-09-29, final review I1): `RefreshBoard`
 * no longer dispatches this event, and `useBoardFeed.ts` no longer
 * subscribes to it. Kept, with `BoardChannel` and its `routes/channels.php`
 * registration, for the follow-up issue that gives the console its own
 * operator-level Reverb application; until then the 60-second poll is the
 * board's only refresh path.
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
