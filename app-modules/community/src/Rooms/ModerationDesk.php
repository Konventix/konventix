<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Konventix\Community\Data\ModerationLineData;
use Konventix\Community\Data\ModerationMuteData;
use Konventix\Community\Data\ModerationRoomData;
use Konventix\Community\Data\ShoutboxModerationData;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;

/**
 * The moderation console's read side (design §8): the mute list, the lock switch and the latest lines of one event's wall.
 *
 * **This runs on the operator admin host**, which resolves no brand and
 * hardens `BrandScope` to zero rows (ADR-0029). Every query therefore
 * escapes the scope and filters by the room's own brand — never ambient
 * context, and never a relation, because a relation re-applies the scope
 * on the related model (`.ai/rules/app-modules-src.md`).
 *
 * **The desk sees what the room does not**: bodies of removed lines and the
 * reason they were removed. That is spec §4.2's "the desk can see what it
 * acted on", and it is why this is a separate reader from `WallReader`,
 * which never hands a removed body to anyone.
 */
final class ModerationDesk
{
    /** How many of the latest lines the desk lists. */
    public const int RECENT_LINES = 50;

    public function for(string $eventId, ?Room $room): ShoutboxModerationData
    {
        if ($room === null) {
            return new ShoutboxModerationData(eventId: $eventId, room: null, mutes: [], lines: [], moderationUrl: $this->moderationUrl($eventId));
        }

        $mutes = $this->mutesInForce($room);
        $lines = Message::withoutBrandScope()
            ->forBrand($room->brand_id)
            ->where('room_id', $room->id)
            ->orderByDesc('id')
            ->limit(self::RECENT_LINES)
            ->get();

        $profiles = $this->profiles([
            ...$lines->pluck('author_user_id')->all(),
            ...$mutes->pluck('user_id')->all(),
        ]);

        return new ShoutboxModerationData(
            eventId: $eventId,
            room: new ModerationRoomData(
                id: $room->id,
                lockedAt: $room->locked_at?->toIso8601String(),
                lockedReason: $room->locked_reason,
                closedAt: $room->closed_at?->toIso8601String(),
            ),
            mutes: $mutes
                ->map(fn (RoomMute $mute): ModerationMuteData => new ModerationMuteData(
                    userId: $mute->user_id,
                    displayName: $profiles[$mute->user_id]['displayName'] ?? null,
                    username: $profiles[$mute->user_id]['username'] ?? null,
                    reason: $mute->reason,
                    expiresAt: $mute->expires_at?->toIso8601String(),
                    mutedAt: $mute->created_at?->toIso8601String() ?? '',
                ))
                ->values()
                ->all(),
            lines: $lines
                ->map(fn (Message $message): ModerationLineData => new ModerationLineData(
                    id: $message->id,
                    authorUserId: $message->author_user_id,
                    authorDisplayName: $message->author_user_id === null ? null : ($profiles[$message->author_user_id]['displayName'] ?? null),
                    username: $message->author_user_id === null ? null : ($profiles[$message->author_user_id]['username'] ?? null),
                    body: $message->body,
                    postedAt: $message->created_at?->toIso8601String() ?? '',
                    removedAt: $message->deleted_at?->toIso8601String(),
                    removedReason: $message->deleted_reason,
                ))
                ->all(),
            moderationUrl: $this->moderationUrl($eventId),
        );
    }

    /**
     * Reports left the desk with ADR-0076: they live in the console's one
     * moderation queue, which this links to filtered by the event.
     */
    private function moderationUrl(string $eventId): string
    {
        return route('admin.moderation.index', ['event' => $eventId, 'kind' => 'reports'], absolute: false);
    }

    /**
     * One row per silenced person: their strongest mute in force, the same
     * ordering `RoomMute::strongestInForce()` uses.
     *
     * @return Collection<int, RoomMute>
     */
    private function mutesInForce(Room $room): Collection
    {
        return RoomMute::withoutBrandScope()
            ->forBrand($room->brand_id)
            ->where('room_id', $room->id)
            ->inForce(CarbonImmutable::now()->utc())
            ->orderBy('user_id')
            ->orderByRaw('expires_at DESC NULLS FIRST')
            ->get()
            ->unique('user_id')
            ->values();
    }

    /**
     * @param  array<int, mixed>  $userIds  as `pluck()` hands them over
     * @return array<string, array{displayName: ?string, username: ?string}>
     */
    private function profiles(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, is_string(...))));

        if ($userIds === []) {
            return [];
        }

        $profiles = [];

        foreach (CommunityProfile::query()->whereIn('id', $userIds)->get(['id', 'display_name', 'username']) as $profile) {
            $profiles[(string) $profile->getKey()] = [
                'displayName' => $profile->display_name,
                'username' => $profile->username,
            ];
        }

        return $profiles;
    }
}
