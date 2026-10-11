<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Actions\MarkRoomRead;
use Konventix\Community\Gdpr\CommunityGdprHandler;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomRead;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Spec A7.1 (D-CHT-10): what a person has read in a room — written when the
 * wall is visible, never moving backwards, theirs to export and to erase.
 */
afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/**
 * @return array{0: Room, 1: User, 2: list<Message>}
 */
function readMarkerRoom(string $brandId): array
{
    $matchId = (string) Str::ulid();
    $reader = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject(['read' => [$reader->id]])));

    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => (string) Str::ulid()]);
    $lines = Message::factory()->for($room)->count(3)->create()->sortBy('id')->values()->all();

    return [$room, $reader, $lines];
}

it('moves a person\'s marker forward only, and ignores a line of another room', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [$first, $second, $third]] = readMarkerRoom($brand->getKey());
    $elsewhere = Message::factory()->create();
    $this->actingAs($reader);
    $dispatcher = app(ActionDispatcher::class)->as(Actor::fromPrincipal($reader));

    $dispatcher->dispatch(MarkRoomRead::class, $room, $reader->id, $second->id);
    $dispatcher->dispatch(MarkRoomRead::class, $room, $reader->id, $first->id);
    $dispatcher->dispatch(MarkRoomRead::class, $room, $reader->id, $elsewhere->id);

    expect(RoomRead::withoutBrandScope()->sole()->last_read_message_id)->toBe($second->id);

    $dispatcher->dispatch(MarkRoomRead::class, $room, $reader->id, $third->id);

    expect(RoomRead::withoutBrandScope()->sole()->last_read_message_id)->toBe($third->id);
});

it('accepts a removed line of the same room as the marker', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [, $second]] = readMarkerRoom($brand->getKey());
    $second->forceFill(['deleted_at' => CarbonImmutable::now()])->save();
    $this->actingAs($reader);

    app(ActionDispatcher::class)->as(Actor::fromPrincipal($reader))->dispatch(MarkRoomRead::class, $room, $reader->id, $second->id);

    expect(RoomRead::withoutBrandScope()->sole()->last_read_message_id)->toBe($second->id);
});

it('refuses a marker for a room the person may not read, and in somebody else\'s name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [$first]] = readMarkerRoom($brand->getKey());
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->postJson("/live/rooms/match/{$room->subject_id}/read", ['message' => $first->id])
        ->assertNotFound();

    $this->actingAs($reader);
    expect(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($reader))->dispatch(MarkRoomRead::class, $room, $stranger->id, $first->id))
        ->toThrow(AuthorizationDenied::class)
        ->and(RoomRead::withoutBrandScope()->count())->toBe(0);
});

it('takes a marker over HTTP and hands it back in the snapshot', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [, $second]] = readMarkerRoom($brand->getKey());

    $this->actingAs($reader)
        ->postJson("/live/rooms/match/{$room->subject_id}/read", ['message' => $second->id])
        ->assertNoContent();

    $this->actingAs($reader)
        ->getJson("/live/rooms/match/{$room->subject_id}/messages")
        ->assertOk()
        ->assertJsonPath('lastReadMessageId', $second->id);
});

it('exports and erases a person\'s markers, and the sweep takes them with the room\'s lines', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [$first]] = readMarkerRoom($brand->getKey());
    $this->actingAs($reader);
    app(ActionDispatcher::class)->as(Actor::fromPrincipal($reader))->dispatch(MarkRoomRead::class, $room, $reader->id, $first->id);

    $export = app(CommunityGdprHandler::class)->exportFor(SubjectRef::forUser($reader->id));

    expect($export['room_reads'])->toHaveCount(1)
        ->and($export['room_reads'][0]['room_id'])->toBe($room->id)
        ->and($export['room_reads'][0]['last_read_message_id'])->toBe($first->id);

    app(CommunityGdprHandler::class)->delete(SubjectRef::forUser($reader->id), DeletionMode::Erase);

    expect(RoomRead::withoutBrandScope()->count())->toBe(0);

    // And the sweep, for somebody who was never erased.
    $other = User::factory()->create();
    RoomRead::query()->forceCreate(['brand_id' => $room->brand_id, 'room_id' => $room->id, 'user_id' => $other->id, 'last_read_message_id' => $first->id]);
    $room->forceFill(['closed_at' => CarbonImmutable::parse('2026-10-18T20:00:00Z')])->save();
    CarbonImmutable::setTestNow('2027-02-01T00:00:00Z');

    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(RoomRead::withoutBrandScope()->count())->toBe(0);
});

it('exports every marker with its room\'s title, reading the rooms once', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [$first]] = readMarkerRoom($brand->getKey());
    $rooms = [$room, ...Room::factory()->count(2)->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => (string) Str::ulid()])->all()];

    foreach ($rooms as $each) {
        $line = Message::factory()->for($each)->create(['author_user_id' => $reader->id]);
        RoomRead::query()->forceCreate(['brand_id' => $each->brand_id, 'room_id' => $each->id, 'user_id' => $reader->id, 'last_read_message_id' => $line->id]);
    }

    $roomReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$roomReads): void {
        if (str_contains($query->sql, 'from "community_rooms"')) {
            $roomReads++;
        }
    });

    $export = app(CommunityGdprHandler::class)->exportFor(SubjectRef::forUser($reader->id));

    expect($export['room_reads'])->toHaveCount(3)
        ->and(array_column($export['room_reads'], 'room_title'))->toBe(['Fixture match', 'Fixture match', 'Fixture match'])
        ->and(array_column($export['shoutbox_messages'], 'room_title'))->toBe(['Fixture match', 'Fixture match', 'Fixture match'])
        ->and($roomReads)->toBe(1);
});

it('sweeps a closed room that holds only read markers, without touching a room still open', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader] = readMarkerRoom($brand->getKey());
    Message::withoutBrandScope()->where('room_id', $room->id)->delete();
    $open = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => (string) Str::ulid(), 'event_id' => (string) Str::ulid()]);

    RoomRead::query()->forceCreate(['brand_id' => $room->brand_id, 'room_id' => $room->id, 'user_id' => $reader->id, 'last_read_message_id' => (string) Str::ulid()]);
    RoomRead::query()->forceCreate(['brand_id' => $open->brand_id, 'room_id' => $open->id, 'user_id' => $reader->id, 'last_read_message_id' => (string) Str::ulid()]);
    $room->forceFill(['closed_at' => CarbonImmutable::parse('2026-10-18T20:00:00Z')])->save();
    CarbonImmutable::setTestNow('2027-02-01T00:00:00Z');

    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(RoomRead::withoutBrandScope()->pluck('room_id')->all())->toBe([$open->id]);
});

it('keeps a marker on a removed line (a tombstone) and exports it (#428)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);
    [$room, $reader, [$first, $second]] = readMarkerRoom($brand->getKey());
    $this->actingAs($reader);
    $second->forceFill(['deleted_at' => now(), 'deleted_by_user_id' => (string) Str::ulid(), 'deleted_reason' => 'Spam'])->save();

    app(ActionDispatcher::class)->as(Actor::fromPrincipal($reader))->dispatch(MarkRoomRead::class, $room, $reader->id, $second->id);

    $export = app(CommunityGdprHandler::class)->exportFor(SubjectRef::forUser($reader->id));

    expect($second->refresh()->isRemoved())->toBeTrue()
        ->and(RoomRead::withoutBrandScope()->sole()->last_read_message_id)->toBe($second->id)
        ->and($export['room_reads'])->toHaveCount(1)
        ->and($export['room_reads'][0]['last_read_message_id'])->toBe($second->id);
});
