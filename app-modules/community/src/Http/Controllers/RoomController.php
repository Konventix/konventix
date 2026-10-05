<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Community\Actions\EnterRoom;
use Konventix\Community\Actions\LeaveRoom;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Data\ShoutboxFeedData;
use Konventix\Community\Data\ShoutboxPresenceData;
use Konventix\Community\Data\ShoutboxRoomData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Exceptions\ShoutboxWriteException;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Community\Rooms\EventRooms;
use Konventix\Community\Rooms\WallReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Hub\ActiveEventContext;

/**
 * The participant's room at `/live/shoutbox` (design §8) and its JSON
 * endpoints — dispatcher-only (spec D1): reads through `RoomMessagesQuery`,
 * writes through `PostMessage`, `EnterRoom`, `LeaveRoom`. A read the room
 * refuses is a 404 (D2); the heartbeat keeps its 403 until slice 3 answers
 * it with "leave" (#352).
 *
 * The room is always derived from the member's running event, never named
 * by the client (D-COM-03).
 */
final class RoomController
{
    public function __construct(
        private readonly EventRooms $rooms,
        private readonly WallReader $wall,
    ) {}

    public function show(Request $request, ActionDispatcher $dispatcher): Response
    {
        $room = $this->eventRoom();
        $messages = $this->readable($dispatcher, $room);

        return Inertia::render('community/live/Room', [
            'room' => new ShoutboxRoomData(
                eventName: app(ActiveEventContext::class)->current()?->eventName,
                wall: $this->wall->wall($room, $messages, $this->viewerId($request), WallReader::PAGE_SIZE),
                presence: $this->wall->presence($room),
            ),
        ]);
    }

    /**
     * One page of the wall by id: `after` for the reconciliation a client
     * runs when its socket comes back, `before` for scrolling upward.
     * `since` — the `syncedAt` of the client's previous answer — adds the
     * removals of lines it already holds (`WallReader::after()`).
     */
    public function messages(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->eventRoom();
        $messages = $this->readable($dispatcher, $room);

        $validated = $request->validate([
            'after' => ['required_without:before', 'nullable', 'ulid'],
            'before' => ['required_without:after', 'nullable', 'ulid'],
            'since' => ['nullable', 'date'],
        ]);

        return new JsonResponse($this->feed($room, $messages, $validated)->toArray());
    }

    /**
     * `throttle:shoutbox-post` has already spent the coarse half of
     * D-COM-09's budget; `PostMessage` holds the per-room half and every
     * other rule.
     */
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->eventRoom();
        $this->readable($dispatcher, $room);

        return $this->post($request, $dispatcher, $room);
    }

    public function presence(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->eventRoom();

        $validated = $request->validate([
            'status' => ['required', Rule::in([ConnectionStatus::Online->value, ConnectionStatus::Away->value])],
        ]);

        // A refused heartbeat stays the 403 it always was (D-COM-03) and
        // records nothing: `EnterRoom` is refused before it writes.
        $dispatcher->dispatch(EnterRoom::class, $room, $this->viewer($request), ConnectionStatus::from((string) $validated['status']));

        return new JsonResponse(array_map(
            static fn (ShoutboxPresenceData $row): array => $row->toArray(),
            $this->wall->presence($room),
        ));
    }

    public function leave(Request $request, ActionDispatcher $dispatcher): HttpResponse
    {
        $dispatcher->dispatch(LeaveRoom::class, $this->eventRoom(), $this->viewer($request));

        return response()->noContent();
    }

    /**
     * @param  Builder<Message>  $messages
     * @param  array<string, mixed>  $validated
     */
    private function feed(Room $room, Builder $messages, array $validated): ShoutboxFeedData
    {
        $after = $validated['after'] ?? null;
        $since = $validated['since'] ?? null;

        return is_string($after)
            ? $this->wall->after($room, $messages, $after, is_string($since) ? CarbonImmutable::parse($since)->utc() : null)
            : $this->wall->before($room, $messages, (string) ($validated['before'] ?? ''));
    }

    private function post(Request $request, ActionDispatcher $dispatcher, Room $room): JsonResponse
    {
        $data = PostMessageData::from($request);

        try {
            /** @var Message $message */
            $message = $dispatcher->dispatch(PostMessage::class, $room, $this->viewerId($request), $data);
        } catch (ShoutboxWriteException $refusal) {
            throw $refusal->toValidationException();
        } catch (AuthorizationDenied) {
            abort(404);
        }

        return new JsonResponse($this->wall->line($message)->toArray(), 201);
    }

    /**
     * @return Builder<Message>
     */
    private function readable(ActionDispatcher $dispatcher, Room $room): Builder
    {
        try {
            return $dispatcher->query(RoomMessagesQuery::class, $room);
        } catch (AuthorizationDenied) {
            abort(404);
        }
    }

    /**
     * The running event's room, created on first read. 404 for a member
     * with no running event: there is no room to name.
     */
    private function eventRoom(): Room
    {
        $event = app(ActiveEventContext::class)->current() ?? abort(404);

        return $this->rooms->ofEvent($event->eventId) ?? abort(404);
    }

    private function viewer(Request $request): Authenticatable
    {
        return $request->user() ?? abort(401);
    }

    private function viewerId(Request $request): string
    {
        return (string) $this->viewer($request)->getAuthIdentifier();
    }
}
