<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Actions\UnlockRoom;
use Konventix\Community\Actions\UnmuteParticipant;
use Konventix\Community\Data\ModerationRoomData;
use Konventix\Community\Data\MuteData;
use Konventix\Community\Data\ShoutboxModerationData;
use Konventix\Community\Http\Controllers\Api\Concerns\ResolvesCommunityRooms;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\DeskRoomParticipantQuery;
use Konventix\Community\Queries\ModerationMessagesQuery;
use Konventix\Community\Rooms\ModerationDesk;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * One event's shoutbox desk through the token API (#737): the console's
 * `ModerationController` over the same Queries and Actions. The reach check
 * (console scope, Community on for the room's brand) is
 * `ModerationRoomQuery`'s, so this controller only dispatches.
 *
 * The writes are API-only, no MCP tools (operator decision): they silence and
 * remove people's words. A token acts without a user id; the audit entry names
 * it (`CommunityActionRecorded`). Like the console, the desk of an event whose
 * wall nobody has opened is empty, and says nothing about whether the event
 * exists on another brand; its writes are a 404.
 */
final class ShoutboxApiController
{
    use ResolvesCommunityRooms;

    #[Endpoint(summary: 'The shoutbox desk of an event: lock state, mutes in force and the latest 50 lines, removed ones with their reason')]
    #[Returns(data: ShoutboxModerationData::class)]
    public function show(Request $request, string $event, ActionDispatcher $dispatcher, ModerationDesk $desk): JsonResponse
    {
        $room = $this->eventRoom($request, $dispatcher, $event);

        return response()->json(['data' => $desk->for($event, $room)->toArray()]);
    }

    #[Endpoint(summary: 'Lock the wall of an event: readable, nobody may post; locking a locked wall keeps the first lock', requestShape: ['reason' => '?string'])]
    #[Returns(data: ModerationRoomData::class)]
    public function lock(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->eventRoomOrFail($request, $dispatcher, $event);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:'.LockRoom::MAX_REASON_LENGTH]])['reason'] ?? null;

        $room = $dispatcher->dispatch(LockRoom::class, $room, $this->actorUserId(), is_string($reason) ? $reason : null);

        return $this->room($room);
    }

    #[Endpoint(summary: 'Unlock the wall of an event')]
    #[Returns(data: ModerationRoomData::class)]
    public function unlock(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $dispatcher->dispatch(UnlockRoom::class, $this->eventRoomOrFail($request, $dispatcher, $event));

        return $this->room($room);
    }

    #[Endpoint(summary: 'Remove a line from the wall as a tombstone with a reason; the room is told only that it is gone', requestShape: ['reason' => 'string'], noContent: true)]
    public function remove(Request $request, string $event, string $message, ActionDispatcher $dispatcher): Response
    {
        $room = $this->eventRoomOrFail($request, $dispatcher, $event);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:'.RemoveMessage::MAX_REASON_LENGTH]])['reason'];

        $line = $dispatcher->query(ModerationMessagesQuery::class, $room)->findOrFail($message);

        $dispatcher->dispatch(RemoveMessage::class, $line, $this->actorUserId(), $reason);

        return response()->noContent();
    }

    #[Endpoint(summary: 'Mute a person on the wall for some minutes, or for the rest of the event; the reason is shown to them', request: MuteData::class, noContent: true)]
    public function mute(Request $request, string $event, string $user, ActionDispatcher $dispatcher): Response
    {
        $room = $this->eventRoomOrFail($request, $dispatcher, $event);
        $data = MuteData::validateAndCreate($request->all());

        // An account Community knows, not any ULID: a mistyped id is a 404
        // and writes no mute (the room desk's rule, applied here too).
        $dispatcher->query(DeskRoomParticipantQuery::class, $room, $user)->firstOrFail();

        $dispatcher->dispatch(MuteParticipant::class, $room, $user, $this->actorUserId(), $data->reason, $data->minutes);

        return response()->noContent();
    }

    #[Endpoint(summary: 'Lift every mute a person is serving on the wall', noContent: true)]
    public function unmute(Request $request, string $event, string $user, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(UnmuteParticipant::class, $this->eventRoomOrFail($request, $dispatcher, $event), $user);

        return response()->noContent();
    }

    private function room(Room $room): JsonResponse
    {
        return response()->json(['data' => new ModerationRoomData(
            id: $room->id,
            lockedAt: $room->locked_at?->toIso8601String(),
            lockedReason: $room->locked_reason,
            closedAt: $room->closed_at?->toIso8601String(),
        )->toArray()]);
    }
}
