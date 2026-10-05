<?php

declare(strict_types=1);

namespace Konventix\Community\Presence;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Data\RoomHeartbeatData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Community\Rooms\WallReader;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The presence heartbeat engine (spec A5), used by the two Actions that are
 * its entry points (`RecordPresenceBeat`, `LeavePresence`; ADR-0015 — nothing
 * calls this from a controller): resolve the room through the registry, let
 * `ConnectionState::enterRoom()` authorise it again (defence in depth: the
 * same four checks as the channel subscription), write both ephemeral axes,
 * and answer with the lists and the viewer's live state.
 *
 * **A person who may no longer read the room is evicted, not just
 * refused.** `enterRoom()` throws when `RoomChannel::join()` says no — a
 * withdrawn entrant, a roster change, a disqualification, a match that moved
 * on, a closed admission. This takes their member out of the room's list at
 * once and answers `leave: true`, which the HTTP layer turns into a 404, and
 * the open client closes the room. The accepted window (D-CHT-03) is one
 * heartbeat, ≤ 60 s. A heartbeat the registry cannot even resolve a room for
 * answers the same, and the stale member ages out of the list by
 * `ConnectionState::LISTED_SECONDS`.
 *
 * **The access check runs once per beat, for the person beating — not for
 * every member on every beat.** Each member's own beat is the re-check of
 * that member; a room of N people would otherwise cost N authorisation
 * queries per beat, N² a minute, which is the load #324 is about.
 *
 * Stateless: nothing is kept on `$this` but collaborators, so it is safe
 * under Octane; the scoped `BrandContext` is read at call time.
 */
final class RoomPresence
{
    /** The `community-presence` limiter: one beat a minute plus visibility flips. */
    public const int MAX_BEATS_PER_MINUTE = 6;

    public function __construct(
        private readonly ConnectionState $connections,
        private readonly WallReader $wall,
    ) {}

    public function beat(?RoomSubjectKind $kind, string $subjectId, Authenticatable $user, ConnectionStatus $status): RoomHeartbeatData
    {
        $room = $this->room($kind, $subjectId);

        if (! $room instanceof Room) {
            return RoomHeartbeatData::makeGone();
        }

        try {
            $this->connections->enterRoom($room, $user);
        } catch (AuthorizationException) {
            $this->connections->leaveRoom($room, $user);

            return RoomHeartbeatData::makeGone();
        }

        if ($status === ConnectionStatus::Away) {
            $this->connections->away($room->brand_id, $user);
        } else {
            $this->connections->online($room->brand_id, $user);
        }

        return new RoomHeartbeatData(
            leave: false,
            presence: $this->wall->presence($room),
            hub: [],
            // The viewer's own `canWrite`, so a person who may read but not
            // write (a moderator in an event room) hears the same "read-only"
            // as the snapshot says, one answer per beat for one person.
            state: $this->wall->liveState(
                $room,
                (string) $user->getAuthIdentifier(),
                canWrite: app(RoomAccess::class)->mayWrite($user, $room),
            ),
        );
    }

    /**
     * Takes the account's own member out of the room's list. Never creates a
     * room (#324: a DELETE could insert one): no room, nothing to leave.
     */
    public function leave(?RoomSubjectKind $kind, string $subjectId, Authenticatable $user): void
    {
        $brandId = app(BrandContext::class)->id();

        if ($kind === null || $brandId === null) {
            return;
        }

        $room = app(RoomResolver::class)->find($kind, $subjectId, $brandId);

        if ($room instanceof Room) {
            $this->connections->leaveRoom($room, $user);
        }
    }

    private function room(?RoomSubjectKind $kind, string $subjectId): ?Room
    {
        $brandId = app(BrandContext::class)->id();

        if ($kind === null || $brandId === null) {
            return null;
        }

        return app(RoomResolver::class)->ensure($kind, $subjectId, $brandId);
    }
}
