<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Community\Gdpr\CommunityGdprHandler;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * Spec A7.4 (D-CHT-12): the event's conclusion closes every room hanging off
 * it, and the sweep keeps each kind's lines for its own number of days —
 * event 30, competition 30, match 90.
 */
afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

function roomRetentionKinds(string $eventId): void
{
    roomsFreshRegistry(
        roomsFakeSubjectType(RoomSubjectKind::Competition, 'competition', [], new ArrayObject, eventId: $eventId, retentionDays: 30),
        roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [], new ArrayObject, eventId: $eventId, retentionDays: 90),
    );
}

it('closes every room of the concluded event, of every kind, at the conclusion instant', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $shoutbox = Room::factory()->create(['subject_id' => $eventId]);
    $competition = Room::factory()->create(['subject_type' => RoomSubjectKind::Competition, 'event_id' => $eventId]);
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => $eventId]);
    $elsewhere = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => (string) Str::ulid()]);

    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));

    foreach ([$shoutbox, $competition, $match] as $room) {
        expect($room->refresh()->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00');
    }

    expect($elsewhere->refresh()->closed_at)->toBeNull();
});

it('closes every room of a cancelled event too, and leaves a room that is already closed alone', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => $eventId]);
    $earlier = CarbonImmutable::parse('2026-10-17T10:00:00Z');
    $closed = Room::factory()->create(['subject_type' => RoomSubjectKind::Competition, 'event_id' => $eventId, 'closed_at' => $earlier]);

    event(new EventCancelled(eventId: $eventId, brandId: $brand->getKey(), reasonCode: 'venue_lost', cancelledAt: '2026-10-18T20:00:00+00:00'));

    expect($match->refresh()->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00')
        ->and($closed->refresh()->closed_at?->toIso8601String())->toBe($earlier->toIso8601String());
});

it('closes an event room an old pod created without its event id, and only that kind', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $legacy = Room::factory()->create(['subject_id' => $eventId, 'event_id' => null]);
    // A match room whose own ULID happens to equal the event id is not the
    // event's room: the subject_id fallback is for the event kind only.
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $eventId, 'event_id' => null]);

    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));

    expect($legacy->refresh()->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00')
        ->and($match->refresh()->closed_at)->toBeNull();
});

it('closes the rooms of an event that ends after community was switched off for the brand (#428)', function (): void {
    $brand = $this->withBrand();

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);

    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));

    expect($room->refresh()->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00');
});

it('clears the lock note and the locker from a swept room', function (): void {
    $this->withBrand();
    roomRetentionKinds((string) Str::ulid());

    $closedAt = CarbonImmutable::parse('2026-10-18T20:00:00Z');
    $room = Room::factory()->create([
        'subject_type' => RoomSubjectKind::Competition,
        'closed_at' => $closedAt,
        'locked_at' => $closedAt->subHour(),
        'locked_by_user_id' => (string) Str::ulid(),
        'locked_reason' => 'Free text about a person',
    ]);
    Message::factory()->for($room)->create();

    CarbonImmutable::setTestNow($closedAt->addDays(31));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    $room->refresh();

    expect($room->locked_at)->toBeNull()
        ->and($room->locked_by_user_id)->toBeNull()
        ->and($room->locked_reason)->toBeNull();
});

it('keeps a match room\'s lines for 90 days and a competition room\'s for 30', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    roomRetentionKinds($eventId);

    $closedAt = CarbonImmutable::parse('2026-10-18T20:00:00Z');
    $competition = Room::factory()->create(['subject_type' => RoomSubjectKind::Competition, 'event_id' => $eventId, 'closed_at' => $closedAt]);
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => $eventId, 'closed_at' => $closedAt]);
    $competitionLine = Message::factory()->for($competition)->create();
    $matchLine = Message::factory()->for($match)->create();

    CarbonImmutable::setTestNow($closedAt->addDays(31));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($competitionLine->id)->exists())->toBeFalse()
        ->and(Message::withoutBrandScope()->whereKey($matchLine->id)->exists())->toBeTrue();

    CarbonImmutable::setTestNow($closedAt->addDays(90));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($matchLine->id)->exists())->toBeFalse()
        ->and(Room::withoutBrandScope()->whereKey($match->id)->exists())->toBeTrue();
});

it('keeps the lines of a kind nobody answers for any more for the longest clock, 90 days', function (): void {
    $this->withBrand();
    roomsFreshRegistry();

    $closedAt = CarbonImmutable::parse('2026-10-18T20:00:00Z');
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'closed_at' => $closedAt]);
    $line = Message::factory()->for($room)->create();

    CarbonImmutable::setTestNow($closedAt->addDays(60));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($line->id)->exists())->toBeTrue();

    CarbonImmutable::setTestNow($closedAt->addDays(90));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($line->id)->exists())->toBeFalse();
});

it('falls back to 90 days and logs the room id when its subject cannot be described', function (): void {
    $this->withBrand();

    $type = Mockery::mock(RoomSubjectType::class);
    $type->shouldReceive('kind')->andReturn(RoomSubjectKind::MatchRoom);
    $type->shouldReceive('module')->andReturn('competition');
    $type->shouldReceive('describe')->andThrow(new RuntimeException('The match is gone, secret text'));
    roomsFreshRegistry($type);

    $closedAt = CarbonImmutable::parse('2026-10-18T20:00:00Z');
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'closed_at' => $closedAt]);
    $line = Message::factory()->for($room)->create();

    Log::spy();

    CarbonImmutable::setTestNow($closedAt->addDays(60));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($line->id)->exists())->toBeTrue();

    CarbonImmutable::setTestNow($closedAt->addDays(90));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($line->id)->exists())->toBeFalse();

    Log::shouldHaveReceived('warning')->with('community.room.describe_failed', ['room_id' => $room->id])->twice();
});

it('exports a line without a room title, and logs the room id, when its subject cannot be described', function (): void {
    $this->withBrand();

    $type = Mockery::mock(RoomSubjectType::class);
    $type->shouldReceive('kind')->andReturn(RoomSubjectKind::MatchRoom);
    $type->shouldReceive('module')->andReturn('competition');
    $type->shouldReceive('describe')->andThrow(new RuntimeException('boom'));
    roomsFreshRegistry($type);

    $subjectId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom]);
    $line = Message::factory()->for($room)->create(['author_user_id' => $subjectId]);

    Log::spy();

    $lines = collect(app(CommunityGdprHandler::class)->exportFor(SubjectRef::forUser($subjectId))['shoutbox_messages'])->keyBy('id');

    expect($lines[$line->id]['room_title'])->toBeNull();
    Log::shouldHaveReceived('warning')->with('community.room.describe_failed', ['room_id' => $room->id])->once();
});

it('still answers to the old command name for one release', function (): void {
    $this->artisan('community:sweep-shoutbox')->assertSuccessful();
});

it('names the room each exported line was said in', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    roomRetentionKinds($eventId);

    $subjectId = (string) Str::ulid();
    $shoutbox = Room::factory()->create(['subject_id' => $eventId]);
    $match = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => $eventId]);
    $inShoutbox = Message::factory()->for($shoutbox)->create(['author_user_id' => $subjectId]);
    $inMatch = Message::factory()->for($match)->create(['author_user_id' => $subjectId]);

    $lines = collect(app(CommunityGdprHandler::class)->exportFor(SubjectRef::forUser($subjectId))['shoutbox_messages'])->keyBy('id');

    expect($lines[$inShoutbox->id]['room_title'])->toBe('Shoutbox')
        ->and($lines[$inMatch->id]['room_title'])->toBe('Fixture match')
        ->and($lines[$inMatch->id]['source'])->toBe('web');
});
