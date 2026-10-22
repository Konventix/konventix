<?php

declare(strict_types=1);

namespace Konventix\Community\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MarkRoomRead;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Actions\UnlockRoom;
use Konventix\Community\Data\MuteData;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Exceptions\ShoutboxWriteException;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\DeskRoomMessageQuery;
use Konventix\Community\Queries\DeskRoomParticipantQuery;
use Konventix\Community\Queries\DeskRoomQuery;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\WallReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: one competition or match room, as the desk inbox's
 * panel works it (spec A7.2) — the lines, a desk line (relayed as `[Orga]`
 * on a live CS2 match), read marker, remove, mute, lock and unlock.
 * Dispatcher-only (spec Part D): the room comes from `DeskRoomQuery`, every
 * write is an Action through the dispatcher, and the JSON is the
 * participant surface's own (`WallReader::snapshot()` / `after()` /
 * `before()` / `line()` over `RoomMessagesQuery`, as `RoomController`
 * answers `community.rooms.messages`), so the shared `RoomWall` renders it
 * unchanged. Console copy.
 *
 * **The one place a room read asks for real names** (`forDesk: true`,
 * ADR-0065 / ADR-0029, D-CMM-09): the participant routes carry handles only,
 * the desk — on the operator host, for a moderator who has to know whom they
 * mute — gets `authorDisplayName` beside the handle.
 *
 * Classed `EventAddressed` like the other id-addressed event-scoped desk
 * controllers (`TournamentDeskController`, `DeskProofController`): the URL
 * names the subject (`{kind}/{subject}`), nothing is filtered by the
 * selection bar, and no page is served (JSON for the desk inbox's panel).
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class RoomDeskController
{
    public function __construct(private readonly WallReader $wall) {}

    public function lines(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->room($dispatcher, $kind, $subject);
        $user = $request->user() ?? abort(401);
        $viewerId = (string) $user->getAuthIdentifier();
        $messages = $dispatcher->query(RoomMessagesQuery::class, $room);

        $validated = $request->validate([
            'after' => ['nullable', 'ulid'],
            'before' => ['nullable', 'ulid'],
            'since' => ['nullable', 'date'],
        ]);

        if (is_string($validated['after'] ?? null)) {
            $since = $validated['since'] ?? null;

            return response()->json($this->wall->after($room, $messages, $validated['after'], is_string($since) ? CarbonImmutable::parse($since)->utc() : null, forDesk: true)->toArray());
        }

        if (is_string($validated['before'] ?? null)) {
            return response()->json($this->wall->before($room, $messages, $validated['before'], forDesk: true)->toArray());
        }

        return response()->json($this->wall->snapshot(
            $room,
            $messages,
            $viewerId,
            canWrite: $dispatcher->can(PostMessage::class, $room, $viewerId),
            canModerate: $dispatcher->can(LockRoom::class, $room, $viewerId),
            viewerRole: app(RoomAccess::class)->roleOf($user, $room),
            forDesk: true,
        )->toArray());
    }

    public function post(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): JsonResponse
    {
        $room = $this->room($dispatcher, $kind, $subject);
        $user = $request->user() ?? abort(401);

        try {
            /** @var Message $message */
            $message = $dispatcher->dispatch(PostMessage::class, $room, (string) $user->getAuthIdentifier(), PostMessageData::from($request));
        } catch (ShoutboxWriteException $refusal) {
            throw $refusal->toValidationException();
        } catch (AuthorizationDenied $denial) {
            // `room()` proved the room and the scope. A desk that moderates
            // the room but may not write it — the subject takes no lines
            // (a finished match) or the person is no staff of the subject —
            // is told "read-only", as on the participant surface
            // (`RoomWriteState`). Any other denial stays a 403.
            if (! $dispatcher->can(LockRoom::class, $room, (string) $user->getAuthIdentifier())) {
                throw $denial;
            }

            throw ShoutboxWriteException::readOnly()->toValidationException();
        }

        return response()->json($this->wall->line($message, forDesk: true)->toArray(), 201);
    }

    public function read(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): Response
    {
        $room = $this->room($dispatcher, $kind, $subject);
        // The same body `RoomWall`'s read marker sends to `community.rooms.read`.
        $messageId = (string) $request->validate(['message' => ['required', 'ulid']])['message'];

        $dispatcher->dispatch(MarkRoomRead::class, $room, (string) $request->user()?->getAuthIdentifier(), $messageId);

        return response()->noContent();
    }

    public function remove(Request $request, string $kind, string $subject, string $message, ActionDispatcher $dispatcher): Response
    {
        $room = $this->room($dispatcher, $kind, $subject);
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'max:'.RemoveMessage::MAX_REASON_LENGTH]])['reason'];

        /** @var Message $line */
        $line = $dispatcher->query(DeskRoomMessageQuery::class, $room, $message)->firstOrFail();

        $dispatcher->dispatch(RemoveMessage::class, $line, (string) $request->user()?->getAuthIdentifier(), $reason);

        return response()->noContent();
    }

    public function mute(Request $request, string $kind, string $subject, string $user, ActionDispatcher $dispatcher): Response
    {
        $room = $this->room($dispatcher, $kind, $subject);
        $data = MuteData::from($request);

        // An account Community knows, not any ULID: a mistyped id is a 404
        // and writes no mute.
        $dispatcher->query(DeskRoomParticipantQuery::class, $room, $user)->firstOrFail();

        $dispatcher->dispatch(MuteParticipant::class, $room, $user, (string) $request->user()?->getAuthIdentifier(), $data->reason, $data->minutes);

        return response()->noContent();
    }

    public function lock(Request $request, string $kind, string $subject, ActionDispatcher $dispatcher): Response
    {
        $room = $this->room($dispatcher, $kind, $subject);
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:'.LockRoom::MAX_REASON_LENGTH]])['reason'] ?? null;

        $dispatcher->dispatch(LockRoom::class, $room, (string) $request->user()?->getAuthIdentifier(), is_string($reason) ? $reason : null);

        return response()->noContent();
    }

    public function unlock(string $kind, string $subject, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(UnlockRoom::class, $this->room($dispatcher, $kind, $subject));

        return response()->noContent();
    }

    private function room(ActionDispatcher $dispatcher, string $kind, string $subject): Room
    {
        /** @var Room */
        return $dispatcher->query(DeskRoomQuery::class, $kind, $subject)->firstOrFail();
    }
}
