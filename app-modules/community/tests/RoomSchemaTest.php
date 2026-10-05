<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Enums\MessageSource;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Spec A3.3 (D-CHT-04): rooms carry the event their clock follows, lines
 * carry a source, and system lines are idempotent per room on a dedupe key.
 */
it('backfills event_id from subject_id for event rooms only', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $matchId = (string) Str::ulid();

    foreach ([['event', $eventId], ['match', $matchId]] as [$kind, $subject]) {
        DB::table('community_rooms')->insert([
            'id' => (string) Str::ulid(),
            'brand_id' => $brand->getKey(),
            'subject_type' => $kind,
            'subject_id' => $subject,
            'event_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $migration = require base_path('app-modules/community/database/migrations/2026_10_06_110000_generalise_community_rooms.php');
    $migration->backfillEventIds();

    expect(DB::table('community_rooms')->where('subject_id', $eventId)->value('event_id'))->toBe($eventId)
        ->and(DB::table('community_rooms')->where('subject_id', $matchId)->value('event_id'))->toBeNull();
});

it('reads the subject kind as Platform\'s enum and gives a factory event room its event', function (): void {
    $this->withBrand();

    $event = Room::factory()->create();
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom]);

    expect($event->refresh()->subject_type)->toBe(RoomSubjectKind::Event)
        ->and($event->event_id)->toBe($event->subject_id)
        ->and($match->refresh()->subject_type)->toBe(RoomSubjectKind::MatchRoom)
        ->and($match->event_id)->toBeNull();
});

it('keeps the subject\'s end apart from the retention clock, and off mass assignment', function (): void {
    $this->withBrand();

    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom]);
    $room->forceFill(['subject_closed_at' => '2026-11-20T15:00:00Z'])->save();

    expect($room->refresh()->subject_closed_at?->toIso8601String())->toBe('2026-11-20T15:00:00+00:00')
        ->and($room->closed_at)->toBeNull()
        ->and((new Room)->isFillable('subject_closed_at'))->toBeFalse()
        ->and((new Room)->isFillable('closed_at'))->toBeFalse();
});

it('stores a web line by default and a system line with no author, kind and params', function (): void {
    $this->withBrand();

    $web = Message::factory()->create();
    $system = Message::factory()->system('recorded', ['scores' => [1 => 2, 2 => 1], 'winnerSide' => 1])->create();

    expect($web->refresh()->source)->toBe(MessageSource::Web)
        ->and($system->refresh()->source)->toBe(MessageSource::System)
        ->and($system->author_user_id)->toBeNull()
        ->and($system->system_kind)->toBe('recorded')
        ->and($system->params)->toBe(['scores' => ['1' => 2, '2' => 1], 'winnerSide' => 1]);
});

it('reads a raw insert without a source back as a web line (the column default)', function (): void {
    $brand = $this->withBrand();
    $room = Room::factory()->create();
    $id = (string) Str::ulid();

    DB::table('community_messages')->insert([
        'id' => $id,
        'brand_id' => $brand->getKey(),
        'room_id' => $room->id,
        'author_user_id' => (string) Str::ulid(),
        'body' => 'Raw',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('community_messages')->where('id', $id)->value('source'))->toBe('web')
        ->and(Message::query()->findOrFail($id)->source)->toBe(MessageSource::Web);
});

it('refuses the same dedupe key twice in one room, and allows it in another and any number of null keys', function (): void {
    $this->withBrand();

    $room = Room::factory()->create();
    $other = Room::factory()->create();

    Message::factory()->for($room)->create(['dedupe_key' => 'history:A']);
    Message::factory()->for($other)->create(['dedupe_key' => 'history:A']);
    Message::factory()->for($room)->count(2)->create(['dedupe_key' => null]);

    expect(fn () => Message::factory()->for($room)->create(['dedupe_key' => 'history:A']))
        ->toThrow(UniqueConstraintViolationException::class);
});
