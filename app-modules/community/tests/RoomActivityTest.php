<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomRead;
use Konventix\Community\Rooms\RoomActivityReader;
use Konventix\Identity\Models\User;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Spec A7.1/A7.2: Community answers, for subjects another module shows, the
 * newest line, a short preview, the viewer's unread count and who spoke
 * last — through Platform's `RoomActivity`, never a table read across
 * modules.
 */
afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('is Community\'s answer to Platform\'s room activity contract', function (): void {
    expect(app(RoomActivity::class))->toBeInstanceOf(RoomActivityReader::class);
});

it('counts lines after the viewer\'s marker, not their own and not removed ones, and previews the newest', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    CarbonImmutable::setTestNow('2026-11-20T14:00:00Z');

    $matchId = (string) Str::ulid();
    $quietId = (string) Str::ulid();
    $viewer = User::factory()->create();
    $opponent = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId, $quietId], new ArrayObject([
        'roles' => [$viewer->id => 'side_a', $opponent->id => 'side_b'],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => (string) Str::ulid()]);

    $read = Message::factory()->for($room)->create(['author_user_id' => $opponent->id]);
    RoomRead::query()->forceCreate(['brand_id' => $room->brand_id, 'room_id' => $room->id, 'user_id' => $viewer->id, 'last_read_message_id' => $read->id]);
    Message::factory()->for($room)->create(['author_user_id' => $viewer->id]);
    Message::factory()->for($room)->create(['author_user_id' => $opponent->id, 'deleted_at' => now()]);
    $newest = Message::factory()->for($room)->create(['author_user_id' => $opponent->id, 'body' => str_repeat('Server 3? ', 20)]);

    $summaries = app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [$matchId, $quietId], $viewer->id);

    expect($summaries[$matchId]->roomId)->toBe($room->id)
        ->and($summaries[$matchId]->unread)->toBe(1)
        ->and(mb_strlen((string) $summaries[$matchId]->preview))->toBeLessThanOrEqual(80)
        ->and($summaries[$matchId]->lastLineAt?->equalTo($newest->created_at))->toBeTrue()
        ->and($summaries[$matchId]->lastAuthorRole)->toBe('side_b')
        ->and($summaries[$quietId]->roomId)->toBeNull()
        ->and($summaries[$quietId]->unread)->toBe(0);
});

it('says "waiting for desk" three minutes after a side spoke with no staff line since, and names system lines', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    CarbonImmutable::setTestNow('2026-11-20T14:00:00Z');

    $matchId = (string) Str::ulid();
    $player = User::factory()->create();
    $desk = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject([
        'roles' => [$player->id => 'side_a', $desk->id => 'staff'],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => (string) Str::ulid()]);
    $reader = app(RoomActivity::class);

    Message::factory()->for($room)->create(['author_user_id' => $player->id]);

    CarbonImmutable::setTestNow('2026-11-20T14:02:59Z');
    expect($reader->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [$matchId], $desk->id)[$matchId]->waitingForDesk)->toBeFalse();

    CarbonImmutable::setTestNow('2026-11-20T14:03:00Z');
    expect($reader->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [$matchId], $desk->id)[$matchId]->waitingForDesk)->toBeTrue();

    Message::factory()->for($room)->create(['author_user_id' => $desk->id]);
    expect($reader->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [$matchId], $desk->id)[$matchId]->waitingForDesk)->toBeFalse();

    Message::factory()->for($room)->system('recorded')->create();
    expect($reader->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [$matchId], $desk->id)[$matchId]->lastAuthorRole)->toBe('system');
});

it('previews the newest spoken line, skipping system lines and a removed newest line, and counts game lines unread without a marker', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    CarbonImmutable::setTestNow('2026-11-20T14:00:00Z');

    $matchId = (string) Str::ulid();
    $viewer = User::factory()->create();
    $opponent = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject([
        'roles' => [$viewer->id => 'side_a', $opponent->id => 'side_b'],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => (string) Str::ulid()]);
    $reader = app(RoomActivity::class);
    $summary = fn () => $reader->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [$matchId], $viewer->id)[$matchId];

    Message::factory()->for($room)->create(['author_user_id' => $opponent->id, 'body' => 'Server 3?']);
    Message::factory()->for($room)->create(['author_user_id' => $viewer->id, 'body' => 'Mein eigener']);
    Message::factory()->for($room)->create(['source' => MessageSource::Game, 'author_user_id' => null, 'author_label' => 'Gegner', 'body' => 'gg wp']);

    // No marker yet: every line but the viewer's own is unread, the game line too.
    expect($summary()->unread)->toBe(2)
        ->and($summary()->preview)->toBe('gg wp')
        ->and($summary()->lastAuthorRole)->toBe('game');

    // A system line is the newest, but the preview names what somebody said.
    $system = Message::factory()->for($room)->system('recorded')->create();
    expect($summary()->preview)->toBe('gg wp')
        ->and($summary()->lastAuthorRole)->toBe('system')
        ->and($summary()->lastLineAt?->equalTo($system->created_at))->toBeTrue();

    // A removed newest line is neither previewed nor counted.
    Message::factory()->for($room)->create(['author_user_id' => $opponent->id, 'body' => 'Weg damit', 'deleted_at' => now()]);
    expect($summary()->preview)->toBe('gg wp')
        ->and($summary()->unread)->toBe(3);
});

it('answers nothing while community is off for the brand', function (): void {
    $brand = $this->withBrand();

    expect(app(RoomActivity::class)->summaries(RoomSubjectKind::MatchRoom, $brand->getKey(), [(string) Str::ulid()], (string) Str::ulid()))->toBe([]);
});
