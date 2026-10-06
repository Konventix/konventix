<?php

declare(strict_types=1);

namespace Konventix\Community\Events;

use Carbon\CarbonImmutable;
use Illuminate\Broadcasting\PrivateChannel;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;

/**
 * A moderator set or lifted a mute on one person in one room (spec A5,
 * #324). The wire message goes to the *muted person's own* private user
 * channel — the one the notification bell already listens on — so their
 * compose box reacts without a reload; nobody else in the room is told.
 *
 * **The domain payload carries no text, the wire payload is computed at
 * send time**, the same split as `ShoutboxMessagePosted`: the reason a
 * moderator typed is read from the mute row inside `broadcastWith()` and
 * exists nowhere a PHP listener could reach. What is sent is the person's
 * *strongest mute in force at that moment* (`RoomMute::strongestInForce()`),
 * not the row that triggered the event: lifting one of two mutes, or adding
 * a shorter one under an indefinite one, must not tell the client it may
 * post. A mute that runs out by time is the client's own countdown, no
 * event.
 */
final readonly class MuteChanged
{
    public function __construct(
        public string $roomId,
        public string $brandId,
        public string $userId,
        public string $changedAt,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('Konventix.Identity.Models.User.'.$this->userId);
    }

    public function broadcastAs(): string
    {
        return 'room.mute.changed';
    }

    /**
     * @return array{roomId: string, muted: bool, reason: ?string, expiresAt: ?string}
     */
    public function broadcastWith(): array
    {
        $room = Room::withoutBrandScope()->forBrand($this->brandId)->find($this->roomId);
        $mute = $room instanceof Room
            ? RoomMute::strongestInForce($room, $this->userId, CarbonImmutable::now()->utc())
            : null;

        return [
            'roomId' => $this->roomId,
            'muted' => $mute instanceof RoomMute,
            'reason' => $mute?->reason,
            'expiresAt' => $mute?->expires_at?->toIso8601String(),
        ];
    }
}
