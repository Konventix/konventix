<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Konventix\Community\Events\MatchRoomMessagePosted;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Builds the announcement of a web line in a match room (spec A4.2): the
 * author's handle from Community's own profile read model, and whether the
 * room's subject calls them staff. Null for every other room.
 */
final class MatchRoomRelay
{
    public function eventFor(Room $room, Message $message, string $authorUserId): ?MatchRoomMessagePosted
    {
        if ($room->subject_type !== RoomSubjectKind::MatchRoom) {
            return null;
        }

        $handle = CommunityProfile::query()->whereKey($authorUserId)->value('username');

        return new MatchRoomMessagePosted(
            matchId: $room->subject_id,
            brandId: $room->brand_id,
            roomId: $room->id,
            messageId: $message->id,
            authorHandle: is_string($handle) && $handle !== '' ? $handle : 'participant',
            isStaff: app(WallReader::class)->roleOfAuthor($room, $authorUserId) === 'staff',
            body: (string) $message->body,
        );
    }
}
