<?php

declare(strict_types=1);

namespace Konventix\Community\Presence;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Community\Data\RoomHeartbeatData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Enums\PresenceScope;
use Konventix\Community\Events\PresenceChanged;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Community\Rooms\WallReader;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * One presence heartbeat or leave, end to end (spec A5), used by the two
 * Actions that are its entry points (`RecordPresenceBeat`, `LeavePresence`;
 * ADR-0015 — nothing calls this from a controller): resolve the room through
 * the registry, let `ConnectionState` authorise it again (defence in depth:
 * the same four checks as the channel subscription) and write both ephemeral
 * axes, tell the room channel what changed, and answer with the lists and the
 * viewer's live state.
 *
 * **A person who may no longer read the room is evicted, not just
 * refused.** `ConnectionState::enter()` throws when `RoomChannel::join()`
 * says no — a withdrawn entrant, a roster change, a disqualification, a
 * match that moved on, a closed admission. This takes their members out of
 * the room's sets at once, announces the leave, and answers `leave: true`
 * (the HTTP layer turns it into a 404), so the open client closes the room.
 * The usual path is earlier: `RecordPresenceBeat::authorize()` denies, and the
 * controller dispatches `LeavePresence` with no scope, which does the same.
 * The accepted window (D-CHT-03) is one heartbeat, <= 60 s. A heartbeat the
 * registry cannot even resolve a room for answers the same, and the stale
 * member ages out by `ConnectionState::LISTED_SECONDS`.
 *
 * **Access is checked for the person beating only — never for every member
 * on every beat.** That is the join check in `ConnectionState::enter()` and
 * the viewer's own `mayWrite()` for the live state: a constant number of
 * checks per beat, whatever the room's size. Each member's own beat is the
 * re-check of that member; a room of N people would otherwise cost N
 * authorisation queries per beat, N² a minute, which is the load #324 is
 * about.
 *
 * **Hub visitors** (`PresenceScope::Hub`) beat from `/live` and are listed
 * as their own group in the event room — and only there. A visitor who has
 * also opened the room is listed in the room's group once, not twice. A
 * hub beat is authorised exactly like a room beat, so the hub group only
 * ever holds people who may read the room.
 *
 * **A leave never creates a room** (#324: a DELETE could insert one): it
 * looks the room up and does nothing when there is none.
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

    public function beat(?RoomSubjectKind $kind, string $subjectId, Authenticatable $user, ConnectionStatus $status, PresenceScope $scope = PresenceScope::Room): RoomHeartbeatData
    {
        $scope = $kind === RoomSubjectKind::Event ? $scope : PresenceScope::Room;
        $room = $this->resolve($kind, $subjectId, create: false);

        // A room that does not exist yet is created only for somebody the
        // subject itself lets read, never for the moderation shortcut (final
        // review C1): the check is paid by the first beat only.
        if ($room === null && $kind !== null && app(RoomAccess::class)->mayCreateRoom($user, $kind, $subjectId)) {
            $room = $this->resolve($kind, $subjectId, create: true);
        }

        if (! $room instanceof Room) {
            return RoomHeartbeatData::makeGone();
        }

        try {
            $change = $this->connections->enter($room, $user, $status, $scope);
        } catch (AuthorizationException) {
            // The window between the Action's decision and this one: take the
            // person off both lists and tell the client to leave.
            $this->leave($kind, $subjectId, $user);

            return RoomHeartbeatData::makeGone();
        }

        if ($change instanceof PresenceChange) {
            $this->announce($room, $user, $change, $scope, $status);
        }

        // Opening the room moves a hub visitor into it: the hub entry goes
        // now, not when its TTL runs out, and the hub group is told.
        if ($scope === PresenceScope::Room && $room->subject_type === RoomSubjectKind::Event
            && $this->connections->leaveRoom($room, $user, PresenceScope::Hub)) {
            $this->announce($room, $user, PresenceChange::Left, PresenceScope::Hub, ConnectionStatus::Offline);
        }

        $here = $this->connections->forRoom($room);
        $hub = $room->subject_type === RoomSubjectKind::Event
            ? array_diff_key($this->connections->forHub($room), $here)
            : [];

        return new RoomHeartbeatData(
            leave: false,
            presence: $this->wall->presenceOf($room, $here),
            hub: $this->wall->presenceOf($room, $hub),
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
     * Takes the account's own member out of the room's list, the hub group
     * or both (`$scope` null), and announces each one that was really there.
     * Never creates a room (#324: a DELETE could insert one): no room,
     * nothing to leave.
     */
    public function leave(?RoomSubjectKind $kind, string $subjectId, Authenticatable $user, ?PresenceScope $scope = null): void
    {
        $room = $this->resolve($kind, $subjectId, create: false);

        if (! $room instanceof Room) {
            return;
        }

        foreach ($scope === null ? PresenceScope::cases() : [$scope] as $each) {
            if ($this->connections->leaveRoom($room, $user, $each)) {
                $this->announce($room, $user, PresenceChange::Left, $each, ConnectionStatus::Offline);
            }
        }
    }

    private function announce(Room $room, Authenticatable $user, PresenceChange $change, PresenceScope $scope, ConnectionStatus $status): void
    {
        event(new PresenceChanged(
            roomId: $room->id,
            brandId: $room->brand_id,
            userId: (string) $user->getAuthIdentifier(),
            change: $change->value,
            group: $scope->value,
            status: $status->value,
            at: CarbonImmutable::now()->utc()->toIso8601String(),
        ));
    }

    private function resolve(?RoomSubjectKind $kind, string $subjectId, bool $create): ?Room
    {
        $brandId = app(BrandContext::class)->id();

        if ($kind === null || $brandId === null) {
            return null;
        }

        return $create
            ? app(RoomResolver::class)->ensure($kind, $subjectId, $brandId)
            : app(RoomResolver::class)->find($kind, $subjectId, $brandId);
    }
}
