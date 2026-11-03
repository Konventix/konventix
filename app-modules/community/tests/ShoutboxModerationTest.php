<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Actions\UnmuteParticipant;
use Konventix\Community\Data\MuteData;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Events\ShoutboxMessageRemoved;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The three moderation verbs and reports through the interactions service (design §4.2–§4.4, §6,
 * §9; D-COM-01, D-COM-04, D-COM-08; task-3-brief.md).
 *
 * **Nothing here touches `community_event_presence`, and that is the
 * point.** D-COM-04 gates moderation on capability alone — an organizer
 * who was never scanned in must still be able to act — and ADR-0067
 * decision 2 forbids Community enforcing anything on the badge. Every case
 * below moderates with a bare ULID for the moderator, no admission
 * anywhere, and succeeds.
 *
 * The capability gate itself (`Permission::ModerateCommunity`) belongs to
 * the surfaces (Task 5); these are the Actions underneath it.
 */
it('lets a room participant report a line through the interactions endpoint, also a removed one, and 404s everyone else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $eventId = (string) Str::ulid();
    $participant = shoutboxActivationAdmitted((string) $brand->getKey(), $eventId);
    $outsider = shoutboxActivationAdmitted((string) $brand->getKey(), (string) Str::ulid());
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $message = Message::factory()->for($room)->create(['body' => 'Unfug']);
    $url = "/interactions/community/message/{$message->id}/reports";

    $this->actingAs($outsider)->postJson($url, ['reason' => 'abuse'])->assertNotFound();
    $this->actingAs($participant)->postJson($url, ['reason' => 'abuse'])->assertNoContent();

    // The tombstone of design §4.2: a removed line can still be reported.
    app(RemoveMessage::class)->handle($message, (string) Str::ulid(), 'Insult');
    $second = shoutboxActivationAdmitted((string) $brand->getKey(), $eventId);
    $this->actingAs($second)->postJson($url, ['reason' => 'spam'])->assertNoContent();

    expect(DB::table('interaction_reports')->where('module', 'community')->where('subject_type', 'message')->where('subject_id', $message->id)->pluck('event_id')->unique()->all())
        ->toBe([$eventId]);
});

it('leaves event_id null on a report about a line in a match room', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $matchId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);
    $message = Message::factory()->for($room)->create();

    $description = app(SubjectTypeRegistry::class)->find('community', 'message')->describe($message->id);

    expect($description->eventId)->toBeNull();
});

it('removes a line once, however often the button is pressed', function (): void {
    $this->withBrand();
    Event::fake([ShoutboxMessageRemoved::class]);

    $room = Room::factory()->create();
    $message = Message::factory()->for($room)->create(['body' => 'Unfug']);
    $firstModerator = (string) Str::ulid();

    app(RemoveMessage::class)->handle($message, $firstModerator, 'Insult');
    // A freshly loaded row, so the guard is proved to read persisted state
    // rather than the instance it just wrote to.
    app(RemoveMessage::class)->handle(Message::query()->findOrFail($message->id), (string) Str::ulid(), 'Zweiter Klick');

    Event::assertDispatchedTimes(ShoutboxMessageRemoved::class, 1);

    // The second call must not rewrite who removed it or why.
    expect(Message::query()->find($message->id)->deleted_by_user_id)->toBe($firstModerator)
        ->and(Message::query()->find($message->id)->deleted_reason)->toBe('Insult');
});

it('keeps the first moderator\'s attribution when two hold the same not-yet-removed copy', function (): void {
    $this->withBrand();
    Event::fake([ShoutboxMessageRemoved::class]);

    $room = Room::factory()->create();
    $message = Message::factory()->for($room)->create(['body' => 'Unfug']);
    $first = (string) Str::ulid();

    // Both moderators loaded the line before either clicked (#324).
    $firstCopy = Message::query()->findOrFail($message->id);
    $secondCopy = Message::query()->findOrFail($message->id);

    app(RemoveMessage::class)->handle($firstCopy, $first, 'Insult');
    $returned = app(RemoveMessage::class)->handle($secondCopy, (string) Str::ulid(), 'Zweiter Klick');

    Event::assertDispatchedTimes(ShoutboxMessageRemoved::class, 1);

    expect($returned->deleted_by_user_id)->toBe($first)
        ->and(Message::query()->findOrFail($message->id)->deleted_reason)->toBe('Insult');
});

it('publishes ShoutboxMessageRemoved once, carrying the desk\'s reason and no body', function (): void {
    $brand = $this->withBrand();
    Event::fake([ShoutboxMessageRemoved::class]);

    $room = Room::factory()->create();
    $message = Message::factory()->for($room)->create(['body' => 'KANARIENVOGEL im Loetkurs']);
    $moderatorId = (string) Str::ulid();

    app(RemoveMessage::class)->handle($message, $moderatorId, 'Insult');

    $dispatched = Event::dispatched(ShoutboxMessageRemoved::class);
    expect($dispatched)->toHaveCount(1);

    /** @var ShoutboxMessageRemoved $removed */
    $removed = $dispatched->first()[0];
    $payload = (array) $removed;

    // Design §9: the organizer's reason travels, the participant's words do
    // not. Asserted as an exact key set *and* as a search for the text, so
    // that neither a renamed field nor an added one can smuggle the body
    // past this test.
    expect(array_keys($payload))
        ->toBe(['messageId', 'roomId', 'brandId', 'removedByUserId', 'reason', 'removedAt'])
        ->and(implode(' ', array_map(strval(...), $payload)))->not->toContain('KANARIENVOGEL')
        ->and($removed->messageId)->toBe($message->id)
        ->and($removed->roomId)->toBe($room->id)
        ->and($removed->brandId)->toBe($brand->getKey())
        ->and($removed->removedByUserId)->toBe($moderatorId)
        ->and($removed->reason)->toBe('Insult');
});

it('writes a mute as a log row with a required reason and a timed expiry', function (): void {
    $this->withBrand();
    $this->travelTo(CarbonImmutable::parse('2026-10-17 20:00:00Z'));

    $room = Room::factory()->create();
    $userId = (string) Str::ulid();
    $moderatorId = (string) Str::ulid();

    $mute = app(MuteParticipant::class)->handle($room, $userId, $moderatorId, 'Spam', 10);

    expect($mute->reason)->toBe('Spam')
        ->and($mute->muted_by_user_id)->toBe($moderatorId)
        ->and($mute->expires_at?->equalTo(CarbonImmutable::parse('2026-10-17 20:10:00Z')))->toBeTrue()
        ->and($mute->brand_id)->toBe($room->brand_id)
        ->and(fn () => app(MuteParticipant::class)->handle($room, $userId, $moderatorId, '   ', 10))
        ->toThrow(InvalidArgumentException::class);
});

it('lifts every mute in force and leaves the log behind', function (): void {
    $this->withBrand();
    $this->travelTo(CarbonImmutable::parse('2026-10-17 20:00:00Z'));

    $room = Room::factory()->create();
    $userId = (string) Str::ulid();
    $moderatorId = (string) Str::ulid();

    // A timed mute under an indefinite one: lifting only the row the
    // console happened to show would leave the person silenced with
    // nothing on screen to explain it.
    app(MuteParticipant::class)->handle($room, $userId, $moderatorId, 'Spam', 10);
    app(MuteParticipant::class)->handle($room, $userId, $moderatorId, 'Dauerhaft', null);

    $lifted = app(UnmuteParticipant::class)->handle($room, $userId);

    $rows = RoomMute::query()->where('room_id', $room->id)->where('user_id', $userId)->get();

    expect($lifted)->toBe(2)
        // Expired, not deleted — the moderation history stays readable.
        ->and($rows)->toHaveCount(2)
        ->and($rows->pluck('reason')->sort()->values()->all())->toBe(['Dauerhaft', 'Spam'])
        ->and($rows->filter(fn (RoomMute $row): bool => $row->isActiveAt(CarbonImmutable::now()->utc())))->toBeEmpty()
        // And the person can write again.
        ->and(app(PostMessage::class)->handle($room, $userId, new PostMessageData('Wieder da'))->exists)->toBeTrue();
});

it('leaves somebody else\'s mute alone when it lifts one', function (): void {
    $this->withBrand();
    $this->freezeTime();

    $room = Room::factory()->create();
    $userId = (string) Str::ulid();
    $otherUserId = (string) Str::ulid();
    $moderatorId = (string) Str::ulid();

    app(MuteParticipant::class)->handle($room, $userId, $moderatorId, 'Spam', 10);
    app(MuteParticipant::class)->handle($room, $otherUserId, $moderatorId, 'Spam', 10);

    expect(app(UnmuteParticipant::class)->handle($room, $userId))->toBe(1)
        ->and(app(UnmuteParticipant::class)->handle($room, $userId))->toBe(0)
        ->and(RoomMute::query()
            ->where('room_id', $room->id)
            ->where('user_id', $otherUserId)
            ->get()
            ->filter(fn (RoomMute $row): bool => $row->isActiveAt(CarbonImmutable::now()->utc())))
        ->toHaveCount(1);
});

it('sets the lock triple together and does not rewrite it on a second lock', function (): void {
    $this->withBrand();

    $room = Room::factory()->create();
    $firstModerator = (string) Str::ulid();

    app(LockRoom::class)->handle($room, $firstModerator, 'Eskaliert');
    // Freshly loaded, so the guard is proved to read persisted state rather
    // than the instance it just wrote to.
    app(LockRoom::class)->handle(Room::query()->findOrFail($room->id), (string) Str::ulid(), 'Zweiter Klick');

    $room->refresh();

    // No constraint ties the three columns; the Action is the only thing
    // that keeps them consistent.
    expect($room->locked_at)->not->toBeNull()
        ->and($room->locked_by_user_id)->toBe($firstModerator)
        ->and($room->locked_reason)->toBe('Eskaliert');
});

it('holds the removal event until the caller\'s own transaction commits', function (): void {
    $this->withBrand();
    Event::fake([ShoutboxMessageRemoved::class]);

    $room = Room::factory()->create();
    $message = Message::factory()->for($room)->create();

    // Removing the line inside a caller's transaction turns the Action's
    // `DB::transaction()` into a savepoint, so a dispatch placed after that
    // transaction returns would broadcast a removal the outer transaction
    // could still roll back.
    DB::transaction(function () use ($message): void {
        app(RemoveMessage::class)->handle($message, (string) Str::ulid(), 'Insult');

        Event::assertNotDispatched(ShoutboxMessageRemoved::class);
    });

    Event::assertDispatchedTimes(ShoutboxMessageRemoved::class, 1);
});

it('refuses a moderation reason longer than its column, in the Action rather than at the database', function (): void {
    $this->withBrand();

    $room = Room::factory()->create();
    $message = Message::factory()->for($room)->create();
    $moderatorId = (string) Str::ulid();

    // All three columns are a `varchar(255)`, and `SQLSTATE[22001] value
    // too long` is a 500 that takes the surrounding transaction with it
    // (.ai/rules/tests.md). Each Action is what has to say no, and each
    // reads the constant that names its own column.
    expect(fn () => app(RemoveMessage::class)->handle($message, $moderatorId, str_repeat('a', RemoveMessage::MAX_REASON_LENGTH + 1)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(MuteParticipant::class)->handle($room, (string) Str::ulid(), $moderatorId, str_repeat('a', MuteData::MAX_REASON_LENGTH + 1), 10))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(LockRoom::class)->handle($room, $moderatorId, str_repeat('a', LockRoom::MAX_REASON_LENGTH + 1)))
        ->toThrow(InvalidArgumentException::class)
        // Refused before any of them wrote anything.
        ->and(Message::query()->findOrFail($message->id)->deleted_at)->toBeNull()
        ->and(RoomMute::query()->where('room_id', $room->id)->count())->toBe(0)
        ->and($room->refresh()->locked_at)->toBeNull();

    // The boundary is the column's own length, not one short of it.
    $atTheLimit = app(RemoveMessage::class)->handle($message, $moderatorId, str_repeat('b', RemoveMessage::MAX_REASON_LENGTH));

    expect($atTheLimit->deleted_reason)->toHaveLength(RemoveMessage::MAX_REASON_LENGTH);
});

it('leaves a closed room alone rather than locking it shut for good', function (): void {
    $this->withBrand();

    $room = Room::factory()->create(['closed_at' => CarbonImmutable::now()->utc()]);

    app(LockRoom::class)->handle($room, (string) Str::ulid(), 'Eskaliert');

    // `UnlockRoom` refuses to clear a lock on a closed room, so a lock
    // applied to one would be permanent and the console would show the wall
    // as "gesperrt" with nothing able to clear it. A closed wall refuses
    // every post on its own, so the lock buys nothing either.
    expect($room->refresh()->locked_at)->toBeNull()
        ->and($room->locked_by_user_id)->toBeNull()
        ->and($room->locked_reason)->toBeNull();
});
