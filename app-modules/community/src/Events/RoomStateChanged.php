<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Konventix\Community\Broadcasting\RoomChannel;

/**
 * A room was locked, unlocked, closed or reopened (spec A5, #352).
 *
 * **No text travels on this event.** `notice` is the `ShoutboxRefusal`
 * value that is in force *after* the change (`room_closed` outranks
 * `room_locked`, as in `PostMessage`) or null when the room accepts lines
 * again; the browser turns it into a sentence in the reader's own
 * language. The desk's lock reason is the desk's and is not sent.
 *
 * Raised only by `Rooms\AnnounceRoomStateChanges`, after the commit, and
 * sent to the room's private channel by `Listeners\BroadcastToRoom`
 * (see `ShoutboxMessagePosted` for why Community sends its own
 * broadcasts). `at` is an ISO-8601 string so the payload survives a queue.
 */
final readonly class RoomStateChanged
{
    public function __construct(
        public string $roomId,
        public string $brandId,
        public string $transition,
        public ?string $notice,
        public string $at,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(RoomChannel::nameFor($this->roomId));
    }

    public function broadcastAs(): string
    {
        return 'room.'.$this->transition;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'roomId' => $this->roomId,
            'state' => $this->transition,
            'notice' => $this->notice,
            'at' => $this->at,
        ];
    }
}
