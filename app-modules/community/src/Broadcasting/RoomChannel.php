<?php

declare(strict_types=1);

namespace Konventix\Community\Broadcasting;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;

/**
 * Authorises one private per-room channel (design §8) — the shoutbox's only
 * realtime surface. `routes/channels.php` registers the pattern and points
 * at this class.
 *
 * **The decision is `Rooms\RoomAccess::mayRead()`** (spec 0.21.0 D1/D2),
 * the one place the room rule lives: `community` on for the room's brand,
 * the resolved brand is the room's, then the moderation capability or
 * admission to the room's event (design §6, D-COM-03/04). The HTTP reads,
 * the heartbeat and the report subject type ask the same class, so the
 * channel and the page cannot drift into two answers about one room.
 *
 * An invented room id is refused, not looked up further.
 */
final class RoomChannel
{
    /**
     * The channel pattern `routes/channels.php` registers. A ULID carries
     * no dot, so the single `{roomId}` placeholder — which Laravel matches
     * as `[^\.]+` — captures the whole id.
     */
    public const string PATTERN = 'community.room.{roomId}';

    /**
     * The channel name for one room, as both the broadcast side
     * (`ShoutboxMessagePosted::broadcastOn()`) and the client's Echo
     * subscription must spell it. One builder so the two cannot drift; the
     * `private-` prefix is `PrivateChannel`'s to add, not this method's.
     */
    public static function nameFor(string $roomId): string
    {
        return 'community.room.'.$roomId;
    }

    public function join(Authenticatable $user, string $roomId): bool
    {
        $room = Room::withoutBrandScope()->find($roomId);

        return $room instanceof Room && app(RoomAccess::class)->mayRead($user, $room);
    }
}
