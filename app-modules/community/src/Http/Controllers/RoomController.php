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
use Konventix\Community\Actions\LeavePresence;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MarkRoomRead;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RecordPresenceBeat;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Data\RoomHeartbeatData;
use Konventix\Community\Data\ShoutboxFeedData;
use Konventix\Community\Data\ShoutboxRoomData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Enums\PresenceScope;
use Konventix\Community\Enums\ShoutboxRefusal;
use Konventix\Community\Exceptions\ShoutboxWriteException;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Community\Queries\RoomQuery;
use Konventix\Community\Rooms\EventRooms;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomWriteState;
use Konventix\Community\Rooms\WallReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The participant's room at `/live/shoutbox` (design §8) and its JSON
 * endpoints — dispatcher-only (spec D1): reads through `RoomMessagesQuery`,
 * writes through `PostMessage`, `RecordPresenceBeat`, `LeavePresence`. A read
 * the room refuses is a 404 (D2); a refused heartbeat answers 404 with
 * `leave: true` (#352).
 *
 * The shoutbox's room is always derived from the member's running event,
 * never named by the client (D-COM-03).
 *
 * And the same for every room kind under `live/rooms/{kind}/{subject}`
 * (spec A3, contract): the room is found or lazily created through
 * `RoomQuery`, which asks the subject's module first, so a stranger never
 * makes a room appear and every refusal is a 404. A person who may read a
 * room but not write it is told so (`ShoutboxRefusal::ReadOnly`, 422).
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

    /**
     * The shoutbox page's heartbeat: the event room of the member's running
     * event (D-COM-03 — the client never names the room). Same answer as
     * `roomPresence()`; no running event is the same 404 `leave: true`.
     */
    public function presence(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $event = app(ActiveEventContext::class)->current();

        if ($event === null) {
            return new JsonResponse(RoomHeartbeatData::makeGone()->toArray(), 404);
        }

        return $this->roomPresence($request, RoomSubjectKind::Event->value, $event->eventId, $dispatcher);
    }

    public function leave(Request $request, ActionDispatcher $dispatcher): HttpResponse
    {
        $event = app(ActiveEventContext::class)->current();

        return $event === null
            ? response()->noContent()
            : $this->roomLeave($request, RoomSubjectKind::Event->value, $event->eventId, $dispatcher);
    }

    /**
     * Without a cursor: the room as a panel opens it (`RoomSnapshotData`).
     * With `after`/`before`: one page, exactly as the shoutbox's feed.
     */
    public function roomMessages(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->subjectRoom($dispatcher, $kind, $subject);
        $messages = $this->readable($dispatcher, $room);

        $validated = $request->validate([
            'after' => ['nullable', 'ulid'],
            'before' => ['nullable', 'ulid'],
            'since' => ['nullable', 'date'],
        ]);

        if (is_string($validated['after'] ?? null) || is_string($validated['before'] ?? null)) {
            return new JsonResponse($this->feed($room, $messages, $validated)->toArray());
        }

        $viewerId = $this->viewerId($request);

        return new JsonResponse($this->wall->snapshot(
            $room,
            $messages,
            $viewerId,
            canWrite: $dispatcher->can(PostMessage::class, $room, $viewerId),
            canModerate: $dispatcher->can(LockRoom::class, $room, $viewerId),
            viewerRole: app(RoomAccess::class)->roleOf($this->viewer($request), $room),
        )->toArray());
    }

    /**
     * `throttle:shoutbox-post` and `PostMessage`'s per-room budget, as
     * `store()`.
     */
    public function roomStore(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->subjectRoom($dispatcher, $kind, $subject);
        $this->readable($dispatcher, $room);

        return $this->post($request, $dispatcher, $room);
    }

    /**
     * The presence heartbeat (spec A5): this account is connected and looking
     * at this room. Answers with `RoomHeartbeatData` — the room's list, the
     * hub's visitors and the viewer's live state.
     *
     * **The dispatcher decides** (`RecordPresenceBeat::authorize()` asks the
     * room's subject type). A denial — no such room for this person, not a
     * reader any more — writes nothing, takes the person off the list
     * (`LeavePresence`) and answers 404 with `leave: true`, which tells their
     * open client to close the room. 404 rather than 403: whether a room
     * exists for somebody is not for them to learn.
     */
    public function roomPresence(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([ConnectionStatus::Online->value, ConnectionStatus::Away->value])],
            'scope' => ['sometimes', Rule::in([PresenceScope::Room->value, PresenceScope::Hub->value])],
        ]);

        try {
            $result = $dispatcher->dispatch(
                RecordPresenceBeat::class,
                $kind,
                $subject,
                ConnectionStatus::from((string) $validated['status']),
                PresenceScope::tryFrom((string) ($validated['scope'] ?? '')) ?? PresenceScope::Room,
            );
        } catch (AuthorizationDenied) {
            // Off both lists, whichever group the beat was for.
            $dispatcher->dispatch(LeavePresence::class, $kind, $subject);

            return new JsonResponse(RoomHeartbeatData::makeGone()->toArray(), 404);
        }

        return new JsonResponse($result->toArray(), $result->leave ? 404 : 200);
    }

    /**
     * The wall is visible and has shown this line (spec A7.1); the client
     * debounces to one call per 10 s.
     */
    public function roomRead(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): HttpResponse
    {
        $room = $this->subjectRoom($dispatcher, $kind, $subject);
        $validated = $request->validate(['message' => ['required', 'ulid']]);

        try {
            $dispatcher->dispatch(MarkRoomRead::class, $room, $this->viewerId($request), (string) $validated['message']);
        } catch (AuthorizationDenied) {
            abort(404);
        }

        return response()->noContent();
    }

    /**
     * Leaving needs no room authorisation: it only ever removes the caller's
     * own entry (`LeavePresence`), and never creates a room (#324). `scope`
     * is a query parameter (a `keepalive` DELETE carries no body); an absent
     * or unknown one means the room group.
     */
    public function roomLeave(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): HttpResponse
    {
        $dispatcher->dispatch(
            LeavePresence::class,
            $kind,
            $subject,
            PresenceScope::tryFrom((string) $request->query('scope', '')) ?? PresenceScope::Room,
        );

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
            // Every caller ran `readable()` first: a write denial here is
            // "may read, may not write" — the subject no longer takes this
            // person's lines (spec A3.2) — not a stranger. The sentence is
            // the one the composer shows, in `RoomWriteState`'s ruled order:
            // a room closed *and* whose match ended says closed, not read-only.
            $refusal = match (RoomWriteState::refusal($room, canWrite: false)) {
                ShoutboxRefusal::RoomClosed => ShoutboxWriteException::roomClosed(),
                ShoutboxRefusal::RoomLocked => ShoutboxWriteException::roomLocked(),
                default => ShoutboxWriteException::readOnly(),
            };

            throw $refusal->toValidationException();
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
     * The room of `$kind/$subject` for a reader, created on first read
     * (`RoomQuery`). 404 for an unknown kind and for every refusal.
     */
    private function subjectRoom(ActionDispatcher $dispatcher, string $kind, string $subject): Room
    {
        $kindValue = RoomSubjectKind::tryFrom($kind) ?? abort(404);

        try {
            /** @var Room|null $room */
            $room = $dispatcher->query(RoomQuery::class, $kindValue, $subject)->first();
        } catch (AuthorizationDenied) {
            abort(404);
        }

        return $room ?? abort(404);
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
