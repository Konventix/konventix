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
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Rooms\RoomAccess;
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
 * Before any of the four, one invariant: the room's subject must be an
 * **event**. `ShoutboxMessagePosted` publishes `eventId` on the module's
 * contract (spec §9) and this Action is what fills it, from
 * `$room->subject_id`. That is every room 0.9.0 creates — and the day
 * sub-project B creates a match room it would stop being true silently, a
 * `competition_matches` ULID travelling in a field named for an event, with
 * nothing raised and nothing logged. The guard makes that a decision B has
 * to take rather than a wrong value it inherits.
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
     * @throws InvalidArgumentException when the room's subject is not an
     *                                  event, which `eventId` assumes
     */
    public function handle(Room $room, string $authorUserId, PostMessageData $data): Message
    {
        $now = CarbonImmutable::now()->utc();

        $this->guardRoomSubjectIsEvent($room);
        $this->guardRoomAcceptsPosts($room);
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
            eventId: $room->subject_id,
            authorUserId: $authorUserId,
            postedAt: $now->toIso8601String(),
        );

        DB::afterCommit(static fn () => event($posted));

        return $message;
    }

    /**
     * The one invariant behind `ShoutboxMessagePosted.eventId` (spec §9).
     * English and an `InvalidArgumentException`, because a room whose
     * subject is not an event is a programmer's decision that has not been
     * taken yet, not an answer a participant is owed (ADR-0001).
     */
    private function guardRoomSubjectIsEvent(Room $room): void
    {
        if ($room->subject_type !== RoomSubjectKind::Event) {
            throw new InvalidArgumentException(sprintf(
                'Room [%s] hangs off a %s, not an event, so `ShoutboxMessagePosted.eventId` would carry that '
                .'id in a field named for an event (spec §9). Decide what the payload says for a %s room '
                .'before this Action accepts a post in one.',
                $room->id,
                $room->subject_type->value,
                $room->subject_type->value,
            ));
        }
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
