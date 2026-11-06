<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Actions\UnlockRoom;
use Konventix\Community\Data\ModerationRoomData;
use Konventix\Community\Data\MuteData;
use Konventix\Community\Data\RoomLinesData;
use Konventix\Community\Http\Controllers\Api\Concerns\ResolvesCommunityRooms;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\DeskRoomMessageQuery;
use Konventix\Community\Queries\DeskRoomParticipantQuery;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Community\Rooms\WallReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * A competition or match room through the token API (#737): the console desk
 * inbox's panel (`RoomDeskController`) over the same Queries, Actions and
 * `WallReader`. `DeskRoomQuery` decides the room, the scope and who moderates
 * it. Staff posting and read markers are page features and not here; the
 * writes are API-only (operator decision).
 */
final class RoomApiController
{
    use ResolvesCommunityRooms;

    #[Endpoint(summary: 'The lines of a competition or match room as the desk reads them, newest page first; page back with before, forward with after', query: ['before' => 'string', 'after' => 'string'])]
    #[Returns(data: RoomLinesData::class)]
    public function lines(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher, WallReader $wall): JsonResponse
    {
        $room = $this->subjectRoom($request, $dispatcher, $kind, $subject);
        $messages = $dispatcher->query(RoomMessagesQuery::class, $room);

        $validated = $request->validate(['after' => ['nullable', 'ulid'], 'before' => ['nullable', 'ulid'], 'since' => ['nullable', 'date']]);

        if (is_string($validated['after'] ?? null)) {
            $since = $validated['since'] ?? null;
            $feed = $wall->after($room, $messages, $validated['after'], is_string($since) ? CarbonImmutable::parse($since)->utc() : null, forDesk: true);

            return $this->page($room, $feed->lines, $feed->hasMore, $feed->removed, $feed->syncedAt);
        }

        if (is_string($validated['before'] ?? null)) {
            $feed = $wall->before($room, $messages, $validated['before'], forDesk: true);

            return $this->page($room, $feed->lines, $feed->hasMore, [], $feed->syncedAt);
        }

        $first = $wall->wall($room, $messages, $this->apiActor()->id, WallReader::PAGE_SIZE, forDesk: true);

        return $this->page($room, $first->lines, $first->hasOlder, [], $first->syncedAt);
    }

    #[Endpoint(summary: 'Lock a room: readable, nobody may post; locking a locked room keeps the first lock', requestShape: ['reason' => '?string'])]
    #[Returns(data: ModerationRoomData::class)]
    public function lock(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->subjectRoom($request, $dispatcher, $kind, $subject);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:'.LockRoom::MAX_REASON_LENGTH]])['reason'] ?? null;

        return $this->state($dispatcher->dispatch(LockRoom::class, $room, $this->actorUserId(), is_string($reason) ? $reason : null));
    }

    #[Endpoint(summary: 'Unlock a room')]
    #[Returns(data: ModerationRoomData::class)]
    public function unlock(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->state($dispatcher->dispatch(UnlockRoom::class, $this->subjectRoom($request, $dispatcher, $kind, $subject)));
    }

    #[Endpoint(summary: 'Remove a line from a room as a tombstone with a reason', requestShape: ['reason' => 'string'], noContent: true)]
    public function remove(Request $request, string $kind, string $subject, string $message, ActionDispatcher $dispatcher): Response
    {
        $room = $this->subjectRoom($request, $dispatcher, $kind, $subject);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:'.RemoveMessage::MAX_REASON_LENGTH]])['reason'];

        /** @var Message $line */
        $line = $dispatcher->query(DeskRoomMessageQuery::class, $room, $message)->firstOrFail();

        $dispatcher->dispatch(RemoveMessage::class, $line, $this->actorUserId(), $reason);

        return response()->noContent();
    }

    #[Endpoint(summary: 'Mute a person in a room for some minutes, or for the rest of the event; the reason is shown to them', request: MuteData::class, noContent: true)]
    public function mute(Request $request, string $kind, string $subject, string $user, ActionDispatcher $dispatcher): Response
    {
        $room = $this->subjectRoom($request, $dispatcher, $kind, $subject);
        $data = MuteData::validateAndCreate($request->all());

        // An account Community knows, not any ULID: a mistyped id is a 404 and writes no mute.
        $dispatcher->query(DeskRoomParticipantQuery::class, $room, $user)->firstOrFail();

        $dispatcher->dispatch(MuteParticipant::class, $room, $user, $this->actorUserId(), $data->reason, $data->minutes);

        return response()->noContent();
    }

    /**
     * @param  array<int, mixed>  $lines
     * @param  array<int, mixed>  $removed
     */
    private function page(Room $room, array $lines, bool $hasMore, array $removed, string $syncedAt): JsonResponse
    {
        return response()->json(['data' => (new RoomLinesData(
            roomId: $room->id,
            lockedAt: $room->locked_at?->toIso8601String(),
            lockedReason: $room->locked_reason,
            closedAt: $room->closed_at?->toIso8601String(),
            lines: $lines,
            hasMore: $hasMore,
            removed: $removed,
            syncedAt: $syncedAt,
        ))->toArray()]);
    }

    private function state(Room $room): JsonResponse
    {
        return response()->json(['data' => (new ModerationRoomData(
            id: $room->id,
            lockedAt: $room->locked_at?->toIso8601String(),
            lockedReason: $room->locked_reason,
            closedAt: $room->closed_at?->toIso8601String(),
        ))->toArray()]);
    }
}
