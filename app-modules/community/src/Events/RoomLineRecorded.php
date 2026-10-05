<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Data\ShoutboxTombstoneData;
use Konventix\Community\Models\Message;
use Konventix\Community\Rooms\WallReader;

/**
 * A line a listener wrote — a system line now, a game line in slice 4 —
 * was stored. Ids and scalars only; the line itself is read at broadcast
 * time and sent on the room channel under the one name every client already
 * listens to, `shoutbox.message.posted` (contract). `BroadcastToRoom` sends
 * it, as it sends `ShoutboxMessagePosted`.
 */
final readonly class RoomLineRecorded
{
    public function __construct(
        public string $messageId,
        public string $roomId,
        public string $brandId,
        public string $source,
        public string $recordedAt,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(RoomChannel::nameFor($this->roomId));
    }

    public function broadcastAs(): string
    {
        return 'shoutbox.message.posted';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $message = Message::withoutBrandScope()->forBrand($this->brandId)->find($this->messageId);

        // Gone before the broadcast left (the sweep, an erasure): tell the
        // client a tombstone rather than a line it cannot draw.
        if (! $message instanceof Message) {
            return (new ShoutboxTombstoneData(id: $this->messageId, roomId: $this->roomId, removedAt: $this->recordedAt))->toArray();
        }

        return app(WallReader::class)->line($message)->toArray();
    }
}
