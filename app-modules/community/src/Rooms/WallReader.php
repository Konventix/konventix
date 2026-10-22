<?php

declare(strict_types=1);

namespace Konventix\Community\Rooms;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Data\RoomLiveStateData;
use Konventix\Community\Data\RoomSnapshotData;
use Konventix\Community\Data\ShoutboxFeedData;
use Konventix\Community\Data\ShoutboxLineData;
use Konventix\Community\Data\ShoutboxPresenceData;
use Konventix\Community\Data\ShoutboxTombstoneData;
use Konventix\Community\Data\ShoutboxWallData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Enums\RoomReadOnlyReason;
use Konventix\Community\Enums\ShoutboxRefusal;
use Konventix\Community\Exceptions\ShoutboxWriteException;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\EventPresence;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Models\RoomRead;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Community\Presence\PresenceRef;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Spatie\LaravelData\Optional;

/**
 * The participant's read side of one room (design §8): the wall, the pages
 * before and after a cursor, and the presence list.
 *
 * **Every method takes the builder `RoomMessagesQuery` answered — the read
 * is authorised there, and nothing here checks again** (spec 0.21.0 D1).
 * `presence()` takes the room alone and is only ever reached from a surface
 * that ran that Query or `RecordPresenceBeat` first; `ConnectionState::forRoom()`
 * makes no room check of its own.
 *
 * **A removed line leaves here as a tombstone and nothing else.** The row
 * still holds its body, its author and the desk's reason (spec §4.2), and
 * none of the three reaches a participant: `present()` turns it into
 * `ShoutboxTombstoneData`, the same class the removal broadcast is built
 * from, so a client catching up over HTTP learns exactly what the socket
 * would have told it.
 *
 * **Paging is by id** (spec §4.2): ULIDs sort by the instant they were
 * minted, so `id > cursor` is "everything since that line" and runs on the
 * `(room_id, id)` index — no timestamp to trust and no new column.
 *
 * The brand is the Query's: it pins the room's own brand on the builder,
 * which `RoomAccess` has already asserted is the resolved one.
 *
 * **A person is a handle on every participant path** (ADR-0065 point 4,
 * D-CMM-09). `authorUsername` / `username` come from Community's profile read
 * model, and the display name is not read at all unless `$forDesk` is set — the
 * operator console's desk inbox (ADR-0029: real names on the console), which
 * asks for it by name on `RoomDeskController`. The default is the participant,
 * so a new caller that forgets the argument ships handles, not names. A line
 * stores only `author_user_id`, so the handle is resolved at read time and a
 * rename shows on the next read.
 */
final class WallReader
{
    /** How many lines the room page opens with, and how many one scroll upward loads. */
    public const int PAGE_SIZE = 50;

    /** How many lines the hub card shows. */
    public const int CARD_LINES = 5;

    /** How many lines one reconciliation fetch returns before it says "there is more". */
    public const int CATCH_UP_LIMIT = 100;

    /**
     * @param  Builder<Message>  $messages  `RoomMessagesQuery`'s answer for this room
     */
    public function wall(Room $room, Builder $messages, string $viewerId, int $lines, bool $forDesk = false): ShoutboxWallData
    {
        $syncedAt = $this->syncInstant();
        $rows = (clone $messages)->orderByDesc('id')->limit($lines + 1)->get();
        $mute = $this->muteRefusal($room, $viewerId);

        return new ShoutboxWallData(
            roomId: $room->id,
            lines: $this->present($room, $rows->take($lines)->reverse(), $forDesk),
            hasOlder: $rows->count() > $lines,
            notice: $this->roomNotice($room),
            mute: $mute?->getMessage(),
            retryAfterSeconds: $mute?->retryAfterSeconds,
            maxLength: PostMessageData::MAX_BODY_LENGTH,
            syncedAt: $syncedAt,
        );
    }

    /**
     * The room as a panel opens it (`GET live/rooms/{kind}/{subject}/messages`
     * without a cursor): the wall, the channel, who is here, and the
     * viewer's affordances as the dispatcher answered them. The composer's
     * state is `RoomWriteState`'s: closed, then read-only because the subject
     * ended, then locked, then read-only because the subject does not take
     * this viewer's lines (`$canWrite` false). The heartbeat and
     * the `room.*` push say the same thing.
     *
     * @param  Builder<Message>  $messages  `RoomMessagesQuery`'s answer for this room
     */
    public function snapshot(Room $room, Builder $messages, string $viewerId, bool $canWrite, bool $canModerate, ?string $viewerRole, bool $forDesk = false): RoomSnapshotData
    {
        $wall = $this->wall($room, $messages, $viewerId, self::PAGE_SIZE, $forDesk);

        $refusal = RoomWriteState::refusal($room, $canWrite);
        $reason = match ($refusal) {
            ShoutboxRefusal::RoomClosed => RoomReadOnlyReason::Closed,
            ShoutboxRefusal::RoomLocked => RoomReadOnlyReason::Locked,
            ShoutboxRefusal::ReadOnly => RoomReadOnlyReason::ReadOnly,
            default => null,
        };

        return new RoomSnapshotData(
            roomId: $room->id,
            channel: RoomChannel::nameFor($room->id),
            kind: $room->subject_type,
            lines: $wall->lines,
            hasOlder: $wall->hasOlder,
            notice: $this->noticeOf($refusal),
            mute: $wall->mute,
            retryAfterSeconds: $wall->retryAfterSeconds,
            maxLength: $wall->maxLength,
            syncedAt: $wall->syncedAt,
            canWrite: $reason === null,
            canModerate: $canModerate,
            readOnlyReason: $reason,
            presence: $this->presence($room, $forDesk),
            viewerRole: $viewerRole,
            lastReadMessageId: RoomRead::withoutBrandScope()
                ->forBrand($room->brand_id)
                ->where('room_id', $room->id)
                ->where('user_id', $viewerId)
                ->value('last_read_message_id'),
        );
    }

    /**
     * Everything since `$cursor`, oldest first — the reconciliation a client
     * runs when its socket comes back, so a dropped connection does not
     * leave the wall silently frozen. Lines newer than the cursor that were
     * removed in the meantime come back as tombstones among `lines`.
     *
     * `$since` covers what the id cursor cannot: a line the client already
     * held that was removed while it was away. It is the `syncedAt` of the
     * client's previous answer, and `removed` carries a tombstone for every
     * line of this room removed at or after it. "At or after", because
     * `deleted_at` is stored to the second and `syncedAt` is printed to the
     * second — a removal in the same second as the last answer is sent
     * again rather than missed, and applying a tombstone twice changes
     * nothing. A row filter over the room's own index; no new column.
     *
     * @param  Builder<Message>  $messages  `RoomMessagesQuery`'s answer for this room
     */
    public function after(Room $room, Builder $messages, string $cursor, ?CarbonInterface $since = null, bool $forDesk = false): ShoutboxFeedData
    {
        $syncedAt = $this->syncInstant();

        $rows = (clone $messages)
            ->where('id', '>', $cursor)
            ->orderBy('id')
            ->limit(self::CATCH_UP_LIMIT + 1)
            ->get();

        $removed = $since === null ? [] : (clone $messages)
            ->where('id', '<=', $cursor)
            ->where('deleted_at', '>=', $since)
            ->orderBy('id')
            ->get()
            ->map(fn (Message $message): ShoutboxTombstoneData => $this->tombstoneOf($message))
            ->all();

        return new ShoutboxFeedData(
            lines: $this->present($room, $rows->take(self::CATCH_UP_LIMIT), $forDesk),
            hasMore: $rows->count() > self::CATCH_UP_LIMIT,
            removed: $removed,
            syncedAt: $syncedAt,
        );
    }

    /**
     * One page before `$cursor`, oldest first — scrolling upward.
     *
     * @param  Builder<Message>  $messages  `RoomMessagesQuery`'s answer for this room
     */
    public function before(Room $room, Builder $messages, string $cursor, bool $forDesk = false): ShoutboxFeedData
    {
        $rows = (clone $messages)
            ->where('id', '<', $cursor)
            ->orderByDesc('id')
            ->limit(self::PAGE_SIZE + 1)
            ->get();

        return new ShoutboxFeedData(
            lines: $this->present($room, $rows->take(self::PAGE_SIZE)->reverse(), $forDesk),
            hasMore: $rows->count() > self::PAGE_SIZE,
            removed: [],
            syncedAt: $this->syncInstant(),
        );
    }

    /**
     * The line a post or a listener just stored, as the room's channel and the
     * author's compose box receive it.
     */
    public function line(Message $message, bool $forDesk = false): ShoutboxLineData
    {
        $room = Room::withoutBrandScope()->find($message->room_id);
        $authors = $message->author_user_id === null ? [] : [$message->author_user_id];

        return $this->lineOf(
            $message,
            CommunityProfile::usernamesFor($authors),
            $room === null ? [] : $this->rolesIn($room, $authors),
            $forDesk ? $this->displayNames($authors) : null,
        );
    }

    /**
     * The role label of one author in a room (`ShoutboxMessagePosted`'s
     * broadcast asks this), or null in an event room and for nobody.
     */
    public function roleOfAuthor(Room $room, ?string $userId): ?string
    {
        return $userId === null ? null : ($this->rolesIn($room, [$userId])[$userId] ?? null);
    }

    /**
     * Who is here (design §5): everyone active in this room on the
     * connection axis — they opened the wall, so they disclosed themselves
     * to it — each with the Checked-In badge beside the dot when the door
     * has scanned them in. Online first, then away, each by handle.
     *
     * **Not an attendee roster** (ADR-0064). Somebody the door checked in
     * who never opened the wall is not listed: an attendee list is opt-in
     * per person and per event, and being scanned in is no consent to be
     * named to every admitted participant. That drops design §5's
     * "Checked-In + Offline" row. Provisional ruling of the 0.9.0 final
     * review (I1); whether absent people who opted in may appear, by
     * username, is the operator's open question (#324).
     *
     * No account ULID leaves here either (ADR-0064 §3): a row is a handle, a
     * dot, a badge and `ref`, the opaque per-room handle a live delta is
     * keyed by (`PresenceRef`). The handle, never the display name, unless the
     * console's desk asks (`$forDesk`, ADR-0065).
     *
     * The badge is read from Community's own projection and only displayed
     * (ADR-0067 decision 2); nothing here decides anything on it.
     *
     * @return list<ShoutboxPresenceData>
     */
    public function presence(Room $room, bool $forDesk = false): array
    {
        // Reported, not raised: Redis being unreachable empties the list,
        // never the page.
        return $this->presenceOf($room, rescue(fn (): array => app(ConnectionState::class)->forRoom($room), []), $forDesk);
    }

    /**
     * Rows for a set of connections the caller already read — the room's
     * members, or the hub's visitors. Same badge and ordering rules for
     * both; `ref` is the handle a live delta is keyed by.
     *
     * @param  array<string, ConnectionStatus>  $connections  account ULID => status
     * @return list<ShoutboxPresenceData>
     */
    public function presenceOf(Room $room, array $connections, bool $forDesk = false): array
    {
        $userIds = array_map(strval(...), array_keys($connections));

        if ($userIds === []) {
            return [];
        }

        $badged = $room->subject_type === RoomSubjectKind::Event
            ? array_flip(array_values(array_filter(EventPresence::query()
                ->where('event_id', $room->subject_id)
                ->where('checked_in', true)
                ->whereIn('user_id', $userIds)
                ->pluck('user_id')
                ->all(), is_string(...))))
            : [];

        $usernames = CommunityProfile::usernamesFor($userIds);
        $displayNames = $forDesk ? $this->displayNames($userIds) : [];

        $rows = array_map(static fn (string $userId): ShoutboxPresenceData => new ShoutboxPresenceData(
            username: $usernames[$userId] ?? null,
            status: $connections[$userId],
            checkedIn: isset($badged[$userId]),
            ref: PresenceRef::of($room->id, $userId),
            displayName: $forDesk ? ($displayNames[$userId] ?? null) : new Optional,
        ), $userIds);

        $rank = [ConnectionStatus::Online->value => 0, ConnectionStatus::Away->value => 1, ConnectionStatus::Offline->value => 2];

        usort($rows, static fn (ShoutboxPresenceData $a, ShoutboxPresenceData $b): int => [$rank[$a->status->value], $a->username ?? '']
            <=> [$rank[$b->status->value], $b->username ?? '']);

        return $rows;
    }

    /**
     * One person's row, as a delta carries it. Same badge and handle rules as
     * the list; a delta goes to every subscriber of the room channel, so it is
     * always the participant's row.
     */
    public function presenceRow(Room $room, string $userId, ConnectionStatus $status): ShoutboxPresenceData
    {
        return $this->presenceOf($room, [$userId => $status])[0];
    }

    /**
     * What stops this viewer posting right now — the room's notice and the
     * viewer's mute, as the viewer's own sentences. The heartbeat carries it
     * (`RoomHeartbeatData::$state`). Built from the same `RoomWriteState`
     * and mute refusal as `wall()` and `snapshot()`, so a page, a push and a
     * beat cannot disagree. `$canWrite` is the viewer's answer from the
     * room's subject type; the default is "nothing but the room's own state".
     */
    public function liveState(Room $room, string $viewerId, bool $canWrite = true): RoomLiveStateData
    {
        $mute = $this->muteRefusal($room, $viewerId);

        return new RoomLiveStateData(
            notice: $this->roomNotice($room, $canWrite),
            mute: $mute?->getMessage(),
            retryAfterSeconds: $mute?->retryAfterSeconds,
        );
    }

    /**
     * Lines and tombstones in the order given, with one profile read for
     * every author on the page.
     *
     * @param  iterable<Message>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function present(Room $room, iterable $messages, bool $forDesk): array
    {
        $messages = Collection::make($messages)->values();
        $authors = $messages->reject(fn (Message $message): bool => $message->isRemoved())
            ->pluck('author_user_id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->unique()
            ->values()
            ->all();
        $usernames = CommunityProfile::usernamesFor($authors);
        $displayNames = $forDesk ? $this->displayNames($authors) : null;
        $roles = $this->rolesIn($room, $authors);

        return $messages
            ->map(fn (Message $message): array => ($message->isRemoved()
                ? $this->tombstoneOf($message)
                : $this->lineOf($message, $usernames, $roles, $displayNames))->toArray())
            ->all();
    }

    /**
     * The broadcast's tombstone shape and nothing else — never the reason,
     * the organizer, the body or the author (spec §4.2).
     */
    private function tombstoneOf(Message $message): ShoutboxTombstoneData
    {
        return new ShoutboxTombstoneData(
            id: $message->id,
            roomId: $message->room_id,
            removedAt: $message->deleted_at?->toIso8601String() ?? '',
        );
    }

    /**
     * The server's instant for one answer, to the second — what the client
     * hands back as `since` on its next catch-up.
     */
    private function syncInstant(): string
    {
        return CarbonImmutable::now()->utc()->toIso8601String();
    }

    /**
     * @param  array<string, string>  $usernames
     * @param  array<string, string>  $roles
     * @param  array<string, string>|null  $displayNames  only the console's desk passes them; null leaves the key out of the payload
     */
    private function lineOf(Message $message, array $usernames, array $roles, ?array $displayNames = null): ShoutboxLineData
    {
        $source = $message->source;
        $author = $message->author_user_id;

        return new ShoutboxLineData(
            id: $message->id,
            roomId: $message->room_id,
            authorUserId: $author,
            authorUsername: $author === null ? null : ($usernames[$author] ?? null),
            body: $source === MessageSource::System ? null : $message->body,
            postedAt: $message->created_at?->toIso8601String() ?? '',
            source: $source === MessageSource::Web ? new Optional : $source,
            authorRole: $author !== null && isset($roles[$author]) ? $roles[$author] : new Optional,
            authorLabel: $source === MessageSource::Game ? $message->author_label : new Optional,
            systemKind: $source === MessageSource::System ? $message->system_kind : new Optional,
            params: $source === MessageSource::System ? ($message->params ?? []) : new Optional,
            authorDisplayName: $displayNames === null ? new Optional : ($author === null ? null : ($displayNames[$author] ?? null)),
        );
    }

    /**
     * Role labels of the given authors in this room, asked of the room's
     * subject module (`roleOf()`), for competition and match rooms only —
     * an event room has no roles. A label is a display fact, never a
     * permission. One account read per distinct author on the page.
     *
     * @param  array<int, string>  $authorIds
     * @return array<string, string>
     */
    private function rolesIn(Room $room, array $authorIds): array
    {
        if ($room->subject_type === RoomSubjectKind::Event || $authorIds === []) {
            return [];
        }

        $type = app(RoomResolver::class)->typeFor($room);

        if ($type === null) {
            return [];
        }

        $authors = [];

        foreach ($authorIds as $authorId) {
            $author = Auth::getProvider()->retrieveById($authorId);

            if ($author !== null) {
                $authors[] = $author;
            }
        }

        // One subject read for the whole page (`rolesOf()`), not one per author.
        return $type->rolesOf($authors, $room->subject_id);
    }

    /**
     * The real names, for the console's desk inbox only (`$forDesk`): from
     * Community's own profile read model (ADR-0004); operator-global, so
     * there is no brand scope to escape (ADR-0016). A participant path never
     * calls this.
     *
     * @param  array<int, mixed>  $userIds  as `pluck()` hands them over
     * @return array<string, string>
     */
    private function displayNames(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, is_string(...))));

        if ($userIds === []) {
            return [];
        }

        /** @var array<string, string> */
        return CommunityProfile::query()
            ->whereIn('id', $userIds)
            ->pluck('display_name', 'id')
            ->all();
    }

    /**
     * The sentence a refused post would carry, told before anybody types:
     * `RoomWriteState`'s answer, as a sentence.
     */
    private function roomNotice(Room $room, bool $canWrite = true): ?string
    {
        return $this->noticeOf(RoomWriteState::refusal($room, $canWrite));
    }

    private function noticeOf(?ShoutboxRefusal $refusal): ?string
    {
        return match ($refusal) {
            ShoutboxRefusal::RoomClosed => ShoutboxWriteException::roomClosed()->getMessage(),
            ShoutboxRefusal::RoomLocked => ShoutboxWriteException::roomLocked()->getMessage(),
            ShoutboxRefusal::ReadOnly => ShoutboxWriteException::readOnly()->getMessage(),
            default => null,
        };
    }

    /**
     * The muted person is told the reason and the remaining time (D-COM-08)
     * — through the very refusal `PostMessage` would throw, so the sentence
     * and the countdown are the ones a post would get.
     */
    private function muteRefusal(Room $room, string $viewerId): ?ShoutboxWriteException
    {
        $now = CarbonImmutable::now()->utc();
        $mute = RoomMute::strongestInForce($room, $viewerId, $now);

        return $mute === null ? null : ShoutboxWriteException::muted($mute->reason, $mute->expires_at, $now);
    }
}
