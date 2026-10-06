<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Community\Actions\RecordSystemLine;
use Konventix\Community\Events\RoomActivityPinged;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomActivityPings;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The desk's view of room activity (spec A7.2) with real lines from the
 * participant routes and the game bridge — Task 2.4's `RoomActivityReader`
 * answers it; its own `RoomActivityTest` pins the reader in isolation. And
 * Community pings after every stored line of a competition or match room,
 * without text.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:00:00');
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $this->sides, 'competition' => $this->competition] = chatBridgeMatch($this->brand);
    $this->desk = chatBridgeStaff($this->brand);
});

function roomActivityPost(object $test, object $user, string $path, string $body): void
{
    $test->actingAs($user)->postJson($path, ['body' => $body])->assertSuccessful();
}

function roomActivityRoom(string $subjectId): Room
{
    return Room::withoutBrandScope()->where('subject_id', $subjectId)->sole();
}

it('summarises a match room for the desk: preview, unread, role, and waiting after three minutes', function (): void {
    roomActivityPost($this, $this->sides[1], "/live/rooms/match/{$this->match->id}/messages", 'We need an admin, server lag');
    $other = (string) Str::ulid();

    $summaries = app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, (string) $this->brand->getKey(), [$this->match->id, $other], $this->desk->getKey());

    expect($summaries[$this->match->id]->roomId)->toBe(roomActivityRoom($this->match->id)->id)
        ->and($summaries[$this->match->id]->preview)->toBe('We need an admin, server lag')
        ->and($summaries[$this->match->id]->unread)->toBe(1)
        ->and($summaries[$this->match->id]->lastAuthorRole)->toBe('side_a')
        ->and($summaries[$this->match->id]->waitingForDesk)->toBeFalse()
        ->and($summaries[$other]->roomId)->toBeNull()
        ->and($summaries[$other]->unread)->toBe(0);

    $this->travel(3)->minutes();

    expect(app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, (string) $this->brand->getKey(), [$this->match->id], $this->desk->getKey())[$this->match->id]->waitingForDesk)->toBeTrue();

    roomActivityPost($this, $this->desk, "/live/rooms/match/{$this->match->id}/messages", 'Looking into it');

    $after = app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, (string) $this->brand->getKey(), [$this->match->id], $this->desk->getKey())[$this->match->id];

    expect($after->waitingForDesk)->toBeFalse()
        ->and($after->lastAuthorRole)->toBe('staff')
        ->and($after->unread)->toBe(1);
});

it('cuts the preview to 80 characters and leaves removed lines out of it', function (): void {
    roomActivityPost($this, $this->sides[1], "/live/rooms/match/{$this->match->id}/messages", 'kept line');
    roomActivityPost($this, $this->sides[1], "/live/rooms/match/{$this->match->id}/messages", str_repeat('x', 300));

    $summary = fn () => app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, (string) $this->brand->getKey(), [$this->match->id], $this->desk->getKey())[$this->match->id];

    expect(mb_strlen((string) $summary()->preview))->toBe(80)
        ->and(str_ends_with((string) $summary()->preview, '…'))->toBeTrue();

    Message::withoutBrandScope()->where('body', str_repeat('x', 300))->sole()->forceFill(['deleted_at' => now(), 'deleted_reason' => 'spam'])->save();

    expect($summary()->preview)->toBe('kept line');
});

it('names game and system lines by their source', function (): void {
    event(new GameChatReceived($this->match->id, $this->match->brand_id, '01JSESSION0000000000000000', null, 'alpha1', 'glhf', '2026-11-21T19:00:00.000000+00:00'));

    $summary = app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, (string) $this->brand->getKey(), [$this->match->id], $this->desk->getKey())[$this->match->id];
    expect($summary->lastAuthorRole)->toBe('game');

    $this->travel(1)->seconds();
    app(ActionDispatcher::class)->as(Actor::system('community:test'))->dispatch(RecordSystemLine::class, roomActivityRoom($this->match->id), 'started', [], 'activity-test-entry');

    $summary = app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, (string) $this->brand->getKey(), [$this->match->id], $this->desk->getKey())[$this->match->id];
    expect($summary->lastAuthorRole)->toBe('system')
        ->and($summary->waitingForDesk)->toBeFalse();
});

it('pings after every stored line of a competition or match room, without text', function (): void {
    Event::fake([RoomActivityPinged::class]);

    roomActivityPost($this, $this->sides[1], "/live/rooms/match/{$this->match->id}/messages", 'secret plan');
    roomActivityPost($this, $this->sides[1], "/live/rooms/competition/{$this->competition->id}/messages", 'hello all');
    event(new GameChatReceived($this->match->id, $this->match->brand_id, '01JSESSION0000000000000000', null, 'alpha1', 'glhf', '2026-11-21T19:00:00.000000+00:00'));

    Event::assertDispatchedTimes(RoomActivityPinged::class, 3);
    Event::assertDispatched(RoomActivityPinged::class, fn (RoomActivityPinged $ping): bool => $ping->kind === 'match'
        && $ping->subjectId === $this->match->id
        && $ping->brandId === $this->match->brand_id
        && ! str_contains(json_encode($ping, JSON_THROW_ON_ERROR), 'secret plan'));
    Event::assertDispatched(RoomActivityPinged::class, fn (RoomActivityPinged $ping): bool => $ping->kind === 'competition' && $ping->subjectId === $this->competition->id);
});

it('pings for a system line too, and not for a redelivered one', function (): void {
    Event::fake([RoomActivityPinged::class]);
    $room = Room::withoutBrandScope()->where('subject_id', $this->match->id)->first()
        ?? app(RoomResolver::class)->ensure(RoomSubjectKind::MatchRoom, $this->match->id, (string) $this->brand->getKey());
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('community:test'));

    $dispatcher->dispatch(RecordSystemLine::class, $room, 'started', [], 'ping-entry');
    $dispatcher->dispatch(RecordSystemLine::class, $room, 'started', [], 'ping-entry');

    Event::assertDispatchedTimes(RoomActivityPinged::class, 1);
});

it('never lets a failing ping listener into the posting path', function (): void {
    Event::listen(RoomActivityPinged::class, static function (): void {
        throw new RuntimeException('desk listener broke');
    });

    roomActivityPost($this, $this->sides[1], "/live/rooms/match/{$this->match->id}/messages", 'still stored');

    expect(Message::withoutBrandScope()->where('body', 'still stored')->exists())->toBeTrue();
});

it('never pings for an event room', function (): void {
    Event::fake([RoomActivityPinged::class]);
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::Event, 'subject_id' => (string) Str::ulid()]);

    app(RoomActivityPings::class)->afterStored($room);

    Event::assertNotDispatched(RoomActivityPinged::class);
});
