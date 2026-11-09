<?php

declare(strict_types=1);

namespace Konventix\Community\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Events\ShoutboxMessagePosted;
use Konventix\Community\Exceptions\ShoutboxWriteException;
use Konventix\Community\Metrics\RoomLineMetrics;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Rooms\MatchRoomRelay;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomActivityPings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Accepts one shoutbox line (spec §6, D-COM-09; ADR-0015 — an Action per
 * write).
 *
 * **Every rule here is enforced in the Action and not only in the UI**,
 * which is the point of spec §6: a client that ignores the compose box —
 * a replayed request, a script, a stale tab — must still be refused. Four
 * gates, in the order a refusal is cheapest and most honest:
 *
 * 1. a **closed** room (`EventConcluded` set `closed_at`) or a **locked**
 *    one refuses every post; a locked room stays readable (spec §6);
 * 2. a **muted** person is refused while their mute's `expires_at` is in
 *    the future **or null**, and the refusal names the reason and the
 *    remaining time (D-COM-08);
 * 3. the **500-character cap** of spec §4.2, checked here rather than left
 *    to `varchar(500)` — a column overflow is a 500, not an answer;
 * 4. **5 messages per 10 seconds, per person, per room** (D-COM-09).
 *
 * The mute gate reads Community's own `community_room_mutes` and nothing
 * else. It never looks at `community_event_presence`: that table is a
 * badge Community displays and never enforces (ADR-0067 decision 2), and
 * the access gate — whether this person may be in this room at all — is
 * `authorize()` — `RoomAccess::mayWrite()` — which the dispatcher applies
 * before `handle()` runs.
 *
 * The rate limit is a second axis on top of the route's `throttle:
 * shoutbox-post` (`CommunityServiceProvider`): only the Action has resolved
 * the room, so only the Action can hold a per-room budget, and only the
 * Action is reached by a caller who skipped the route.
 *
 * `ShoutboxMessagePosted.eventId` is the room's `event_id` — the event its
 * subject belongs to, for every kind (ADR-0078).
 */
final class PostMessage implements AuthorizesRows, AuthorizingAction
{
    /**
     * D-COM-09: 5 messages per 10 seconds, per person, per room. Enough for
     * a LAN's chatter, tight enough that a bored guest cannot flood the
     * wall. Public because `CommunityServiceProvider`'s named limiter is
     * the coarse outer half of the same budget and must not drift from it.
     */
    public const int MAX_PER_WINDOW = 5;

    public const int WINDOW_SECONDS = 10;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * Spec D2: a participant posts in their own name into a room they may
     * write. `handle()` keeps every business rule (lock, close, mute,
     * length, rate) and its own refusal; this is only "may this person
     * write here at all".
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $room = $arguments[0] ?? null;

        return $room instanceof Room
            && $actor->principal !== null
            && ($arguments[1] ?? null) === $actor->id
            && app(RoomAccess::class)->mayWrite($actor->principal, $room);
    }

    /**
     * @throws ShoutboxWriteException when the room, a mute, the length or
     *                                the rate limit refuses the post
     * @throws InvalidArgumentException when a room that is not an event room
     *                                  has no `event_id`
     */
    public function handle(Room $room, string $authorUserId, PostMessageData $data): Message
    {
        $now = CarbonImmutable::now()->utc();

        $eventId = $this->eventIdOf($room);
        $this->guardRoomAcceptsPosts($this->currentStateOf($room));
        $this->guardNotMuted($room, $authorUserId, $now);
        $body = $this->guardBody($data->body);
        $this->guardRate($room, $authorUserId);

        $message = DB::transaction(function () use ($room, $authorUserId, $body): Message {
            $message = new Message([
                'room_id' => $room->id,
                'source' => MessageSource::Web,
                'author_user_id' => $authorUserId,
                'body' => $body,
            ]);

            // The room's brand, never ambient context and never mass
            // assignment (ADR-0010): the moderation console runs on the
            // operator admin host, where there is no resolved brand at all.
            $message->forceFill(['brand_id' => $room->brand_id]);
            $message->save();

            return $message;
        });

        // Dispatched **after** the commit, not inside the transaction:
        // `Listeners\BroadcastToRoom` sends this same event to the room's
        // channel as it is dispatched, and a broadcast that left before the
        // row was committed would tell a client to fetch a message the next
        // connection cannot see yet.
        //
        // `DB::afterCommit()` rather than a line placed after
        // `DB::transaction()` returns: the placement alone only means
        // "after the commit" while this Action opens the outermost
        // transaction. A caller that wraps it — a console verb muting and
        // removing in one unit, an import, a retention path — turns the
        // transaction above into a savepoint, and the dispatch would leave
        // while the outer transaction is still open. This defers to the
        // outermost commit and runs immediately when there is none, so the
        // guarantee is enforced rather than conventional.
        $posted = new ShoutboxMessagePosted(
            messageId: $message->id,
            roomId: $room->id,
            brandId: $room->brand_id,
            eventId: $eventId,
            authorUserId: $authorUserId,
            postedAt: $now->toIso8601String(),
        );

        DB::afterCommit(static fn () => event($posted));

        // A web line of a match room also goes to the game server (spec
        // A4.2), one of a competition room to the Minecraft servers assigned
        // to it (#760) — only web lines: a game line must not go back.
        $relay = app(MatchRoomRelay::class)->eventFor($room, $message, $authorUserId);

        if ($relay !== null) {
            DB::afterCommit(static fn () => event($relay));
        }

        // The desk's inbox hears that this room changed (spec A7.2): ids
        // only, after the commit, never throwing into this post.
        app(RoomActivityPings::class)->afterStored($room);

        $kind = $room->subject_type;
        DB::afterCommit(static fn () => RoomLineMetrics::count($kind, MessageSource::Web));

        return $message;
    }

    /**
     * `ShoutboxMessagePosted.eventId` is the room's event (spec §9, A3.3).
     * Every room `RoomResolver` creates has one from its subject's
     * `describe()`, and event rooms were backfilled. An event room an old pod
     * created mid-rollout may still lack it: its event is its own subject, so
     * that is the answer (`RoomResolver::find()` also writes it back). Any
     * other room without one is a programmer's error, never a participant's
     * (ADR-0001).
     */
    private function eventIdOf(Room $room): string
    {
        if ($room->event_id !== null) {
            return $room->event_id;
        }

        if ($room->subject_type === RoomSubjectKind::Event) {
            return $room->subject_id;
        }

        throw new InvalidArgumentException(sprintf(
            'Room [%s] (%s) has no event_id, so `ShoutboxMessagePosted.eventId` would carry nothing true. '
            .'Rooms are created through RoomResolver::ensure(), which takes it from the subject\'s describe().',
            $room->id,
            $room->subject_type->value,
        ));
    }

    /**
     * The room's lock and close as the database has them now (#324). The
     * instance a caller hands over may have been read a moment ago — a
     * moderator can lock the wall between that read and this post — so the
     * two columns the gate depends on are read again rather than trusted.
     */
    private function currentStateOf(Room $room): Room
    {
        $current = Room::withoutBrandScope()->whereKey($room->id)->first();

        return $current ?? $room;
    }

    /**
     * Closed before locked: a participant told "the wall is locked" about a
     * room that will never reopen has been told the wrong thing.
     */
    private function guardRoomAcceptsPosts(Room $room): void
    {
        if ($room->closed_at !== null) {
            throw ShoutboxWriteException::roomClosed();
        }

        if ($room->locked_at !== null) {
            throw ShoutboxWriteException::roomLocked();
        }
    }

    /**
     * The strongest mute in force, if any — `RoomMute::strongestInForce()`
     * says which row that is and why it escapes the brand scope.
     * `community_room_mutes` is a log rather than current state, so a person
     * may legitimately carry several rows. The room page asks the same
     * question to tell the person before they type.
     */
    private function guardNotMuted(Room $room, string $authorUserId, CarbonImmutable $now): void
    {
        $mute = RoomMute::strongestInForce($room, $authorUserId, $now);

        if ($mute instanceof RoomMute) {
            throw ShoutboxWriteException::muted($mute->reason, $mute->expires_at, $now);
        }
    }

    /**
     * Trimmed, because trailing whitespace is not a message — and a body of
     * 500 spaces would otherwise pass the cap and render as an empty line.
     */
    private function guardBody(string $body): string
    {
        $trimmed = trim($body);

        if ($trimmed === '') {
            throw ShoutboxWriteException::messageEmpty();
        }

        if (mb_strlen($trimmed) > PostMessageData::MAX_BODY_LENGTH) {
            throw ShoutboxWriteException::messageTooLong(PostMessageData::MAX_BODY_LENGTH);
        }

        return $trimmed;
    }

    /**
     * The budget is spent by an attempt that has passed every other gate,
     * so a muted person hammering the endpoint does not also lock out the
     * minute after their mute lifts.
     */
    private function guardRate(Room $room, string $authorUserId): void
    {
        $key = $this->rateLimiterKey($room, $authorUserId);

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_WINDOW)) {
            throw ShoutboxWriteException::tooManyMessages(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);
    }

    private function rateLimiterKey(Room $room, string $authorUserId): string
    {
        return 'shoutbox-post:'.$room->id.':'.$authorUserId;
    }
}
