<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\PresenceChange;
use Konventix\Community\Presence\PresenceRef;
use Konventix\Community\Rooms\WallReader;

/**
 * Somebody joined, left or flipped between online and away in a room's
 * presence list or its hub group (spec A5, #352). A list delta, not a list:
 * a room of three hundred people must not send three hundred rows to three
 * hundred browsers on every join.
 *
 * **No account id on the wire** (ADR-0064): the row is keyed by `ref`
 * (`PresenceRef`), and the person's handle and badge are read at send time,
 * like a shoutbox line's body, so they exist only inside the browser's
 * message. **The handle, never the display name** (ADR-0065 point 4, D-CMM-09):
 * the delta goes to every subscriber of the room channel, so a name in it is
 * the name on every screen. The domain payload is ULIDs and scalars. Clients
 * reconcile with the full lists every heartbeat, so a delta lost to a dropped
 * socket heals within a minute.
 *
 * Sent by `Listeners\BroadcastToRoom`; raised by `Presence\RoomPresence`
 * directly — presence is Redis-only, there is no transaction to wait for.
 */
final readonly class PresenceChanged
{
    public function __construct(
        public string $roomId,
        public string $brandId,
        public string $userId,
        public string $change,
        public string $group,
        public string $status,
        public string $at,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(RoomChannel::nameFor($this->roomId));
    }

    public function broadcastAs(): string
    {
        return 'presence.changed';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $room = $this->change === PresenceChange::Left->value
            ? null
            : Room::withoutBrandScope()->forBrand($this->brandId)->find($this->roomId);

        return [
            'roomId' => $this->roomId,
            'change' => $this->change,
            'group' => $this->group,
            'ref' => PresenceRef::of($this->roomId, $this->userId),
            'person' => $room instanceof Room
                ? app(WallReader::class)->presenceRow($room, $this->userId, ConnectionStatus::from($this->status))->toArray()
                : null,
        ];
    }
}
