<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RecordSystemLine;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Events\RoomLineRecorded;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Community\Rooms\ModerationDesk;
use Konventix\Community\Rooms\WallReader;
use Konventix\Competition\Events\MatchHistoryRecorded;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * Spec A3.4 / A3.3 and Review Focus 3: a timeline entry becomes one system
 * line in the match room — however often it is delivered — without body or
 * author, never reportable; web lines in a match room carry the author's
 * role label.
 */
function matchTimelineEvent(string $brandId, string $matchId, ?string $entryId = null, string $kind = 'recorded'): MatchHistoryRecorded
{
    return new MatchHistoryRecorded(
        matchId: $matchId,
        competitionId: (string) Str::ulid(),
        brandId: $brandId,
        entryId: $entryId ?? (string) Str::ulid(),
        kind: $kind,
        params: ['scores' => [1 => 2, 2 => 1], 'winnerSide' => 1],
        recordedAt: now()->toIso8601String(),
    );
}

it('writes a timeline entry into the match room once, however often it is delivered, and broadcasts it once', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    Event::fake([RoomLineRecorded::class]);

    $matchId = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject, eventId: $eventId));

    $recorded = matchTimelineEvent($brand->getKey(), $matchId);
    event($recorded);
    event($recorded);

    $line = Message::withoutBrandScope()->sole();

    expect($line->source)->toBe(MessageSource::System)
        ->and($line->system_kind)->toBe('recorded')
        ->and($line->params)->toBe(['scores' => ['1' => 2, '2' => 1], 'winnerSide' => 1])
        ->and($line->author_user_id)->toBeNull()
        ->and($line->body)->toBe('')
        ->and($line->dedupe_key)->toBe('history:'.$recorded->entryId)
        ->and(Room::withoutBrandScope()->sole()->event_id)->toBe($eventId);

    Event::assertDispatchedTimes(RoomLineRecorded::class, 1);
});

it('creates the match room on MatchScheduled, and writes nothing for a match that has no room', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject));

    event(new MatchScheduled(
        matchId: $matchId,
        competitionId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        gameId: null,
        gameMode: null,
        round: 1,
        scheduledAt: now()->toIso8601String(),
        entrantIds: [(string) Str::ulid(), (string) Str::ulid()],
    ));

    expect(Room::withoutBrandScope()->where('subject_id', $matchId)->exists())->toBeTrue();

    // A bye, or a match the module says has no room yet.
    event(matchTimelineEvent($brand->getKey(), (string) Str::ulid()));

    expect(Message::withoutBrandScope()->count())->toBe(0);
});

it('writes no line while community is off for the brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject));

    event(matchTimelineEvent($brand->getKey(), $matchId));

    expect(Room::withoutBrandScope()->count())->toBe(0)
        ->and(Message::withoutBrandScope()->count())->toBe(0);
});

it('shows a system line without body or author, a match-room web line with its author\'s role, and an event-room line unchanged', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    $player = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject([
        'read' => [$player->id], 'write' => [$player->id], 'roles' => [$player->id => 'side_a'],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => (string) Str::ulid()]);

    $this->actingAs($player);
    app(PostMessage::class)->handle($room, $player->id, new PostMessageData('GL HF'));
    Message::factory()->for($room)->system('recorded', ['winnerSide' => 1])->create();

    $messages = app(ActionDispatcher::class)->as(Actor::fromPrincipal($player))->query(RoomMessagesQuery::class, $room);
    $lines = app(WallReader::class)->wall($room, $messages, $player->id, 10)->lines;

    expect($lines[0])->toMatchArray(['authorUserId' => $player->id, 'body' => 'GL HF', 'authorRole' => 'side_a'])
        ->and($lines[0])->not->toHaveKey('source')
        ->and($lines[1])->toMatchArray(['source' => 'system', 'systemKind' => 'recorded', 'params' => ['winnerSide' => 1], 'body' => null, 'authorUserId' => null])
        ->and($lines[1])->not->toHaveKey('authorRole');

    $eventRoom = Room::factory()->create();
    $eventLine = Message::factory()->for($eventRoom)->create();

    expect(array_keys(app(WallReader::class)->line($eventLine)->toArray()))
        ->toBe(['id', 'roomId', 'authorUserId', 'authorDisplayName', 'body', 'postedAt']);
});

it('broadcasts a recorded line on the room channel under the shoutbox name, without text in the event', function (): void {
    $this->withBrand();

    $room = Room::factory()->create();
    $line = Message::factory()->for($room)->system('started')->create();
    $recorded = new RoomLineRecorded(messageId: $line->id, roomId: $room->id, brandId: $room->brand_id, source: 'system', recordedAt: now()->toIso8601String());

    expect($recorded->broadcastAs())->toBe('shoutbox.message.posted')
        ->and((string) $recorded->broadcastOn())->toBe('private-community.room.'.$room->id)
        ->and($recorded->broadcastWith())->toMatchArray(['id' => $line->id, 'source' => 'system', 'systemKind' => 'started'])
        ->and(Event::hasListeners(RoomLineRecorded::class))->toBeTrue();
});

/**
 * S15-10: `community_room_lines_total{kind,source}` counts every stored
 * line — a redelivery stores none and counts none.
 */
function roomLinesMetricsRendered(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

it('counts a system line once under its room kind and source, however often it is delivered', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject));

    $recorded = matchTimelineEvent($brand->getKey(), $matchId);
    event($recorded);
    event($recorded);

    expect(roomLinesMetricsRendered())->toContain('konventix_community_room_lines_total{kind="match",source="system"} 1');
});

it('counts a web line under its room kind and source', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $author = (string) Str::ulid();
    $eventRoom = Room::factory()->create();
    $competitionRoom = Room::factory()->create(['subject_type' => RoomSubjectKind::Competition, 'event_id' => (string) Str::ulid()]);

    app(PostMessage::class)->handle($eventRoom, $author, new PostMessageData('Moin'));
    app(PostMessage::class)->handle($competitionRoom, $author, new PostMessageData('Moin'));
    app(PostMessage::class)->handle($competitionRoom, $author, new PostMessageData('Nochmal'));

    expect(roomLinesMetricsRendered())
        ->toContain('konventix_community_room_lines_total{kind="event",source="web"} 1')
        ->toContain('konventix_community_room_lines_total{kind="competition",source="web"} 2');
});

it('renders a system line without an author in an event room, on the wall, over HTTP and on the desk', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $room = Room::factory()->create(['subject_id' => $eventId, 'event_id' => $eventId]);
    Message::factory()->for($room)->system('recorded', ['winnerSide' => 1])->create();

    $this->actingAs($member)->getJson("/live/rooms/event/{$eventId}/messages")
        ->assertOk()
        ->assertJsonPath('lines.0.authorUserId', null)
        ->assertJsonPath('lines.0.authorDisplayName', null)
        ->assertJsonPath('lines.0.source', 'system')
        ->assertJsonPath('lines.0.systemKind', 'recorded');

    $desk = app(ModerationDesk::class)->for($eventId, $room);

    expect($desk->lines)->toHaveCount(1)
        ->and($desk->lines[0]->authorUserId)->toBeNull()
        ->and($desk->lines[0]->authorDisplayName)->toBeNull();
});

it('stores no second line, event or count when a concurrent writer wins the unique index after the exists-check', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Event::fake([RoomLineRecorded::class]);

    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => (string) Str::ulid()]);
    $racing = true;

    // The other writer slips its line in right after this one asked "seen?".
    DB::listen(function (QueryExecuted $query) use (&$racing, $room): void {
        if ($racing && str_contains($query->sql, 'community_messages') && str_contains($query->sql, 'exists')) {
            $racing = false;
            Message::factory()->for($room)->system('recorded')->create(['dedupe_key' => 'history:raced']);
        }
    });

    $result = app(RecordSystemLine::class)->handle($room, 'recorded', [], 'history:raced');

    expect($result)->toBeNull()
        ->and($racing)->toBeFalse()
        ->and(Message::withoutBrandScope()->where('room_id', $room->id)->count())->toBe(1)
        ->and(roomLinesMetricsRendered())->not->toContain('konventix_community_room_lines_total{kind="match",source="system"}');

    Event::assertNotDispatched(RoomLineRecorded::class);
});
