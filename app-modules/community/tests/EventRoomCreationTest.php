<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\EventSummary;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Final review C1 and I1 (0.21.0): an event room is only ever created for an
 * event that really exists on the brand asking, never by a moderator's
 * shortcut; and a room created after its event concluded is born closed, so
 * the retention sweep can pick it up.
 */
afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** The contract event that makes an event known to Community. */
function eventRoomsAnnounce(string $brandId, string $eventId): void
{
    event(new EventCreated(
        eventId: $eventId,
        brandId: $brandId,
        slug: 'kon-fest-'.Str::lower(Str::random(6)),
        name: 'Kon Fest',
        startsAt: '2026-10-16 18:00:00',
        endsAt: '2026-10-18 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));
}

it('answers 404 and creates no room when a moderator of brand A names an event of brand B or one that does not exist', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->withDomain('brand-b.test')->create();
    $this->activateModule('community', $brandB);

    $foreignEvent = (string) Str::ulid();
    eventRoomsAnnounce($brandB->getKey(), $foreignEvent);
    $moderator = roomsGrant(User::factory()->create(), $brandA->getKey(), Permission::ModerateCommunity->value);

    foreach ([$foreignEvent, (string) Str::ulid()] as $eventId) {
        $this->actingAs($moderator)->getJson("/live/rooms/event/{$eventId}/messages")->assertNotFound();
        $this->actingAs($moderator)
            ->postJson("/live/rooms/event/{$eventId}/presence", ['status' => 'online'])
            ->assertNotFound();
    }

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('leaves brand B\'s own shoutbox working after brand A\'s moderator probed its event', function (): void {
    $brandA = $this->withBrand();
    $this->activateModule('community', $brandA);
    $brandB = Brand::factory()->withDomain('brand-b.test')->create();
    $this->activateModule('community', $brandB);

    $eventId = (string) Str::ulid();
    eventRoomsAnnounce($brandB->getKey(), $eventId);
    $moderator = roomsGrant(User::factory()->create(), $brandA->getKey(), Permission::ModerateCommunity->value);

    $this->actingAs($moderator)->getJson("/live/rooms/event/{$eventId}/messages")->assertNotFound();
    $this->actingAs($moderator)->postJson("/live/rooms/event/{$eventId}/presence", ['status' => 'online'])->assertNotFound();

    $member = shoutboxActivationAdmitted($brandB->getKey(), $eventId);

    $this->actingAs($member)->getJson('http://brand-b.test/live/shoutbox/messages?after='.str_repeat('0', 26))->assertOk();

    expect(Room::withoutBrandScope()->where('subject_id', $eventId)->pluck('brand_id')->all())->toBe([$brandB->getKey()]);
});

it('still lets a moderator read an existing event room of their own brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    eventRoomsAnnounce($brand->getKey(), $eventId);
    $room = Room::factory()->create(['subject_id' => $eventId]);
    Message::factory()->for($room)->system('recorded')->create();
    $moderator = roomsGrant(User::factory()->create(), $brand->getKey(), Permission::ModerateCommunity->value);

    $this->actingAs($moderator)->getJson("/live/rooms/event/{$eventId}/messages")->assertOk();
});

it('lets an admitted viewer create the event room lazily', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    eventRoomsAnnounce($brand->getKey(), $eventId);
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);

    expect(Room::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($member)->getJson("/live/rooms/event/{$eventId}/messages")->assertOk();

    expect(Room::withoutBrandScope()->where('subject_id', $eventId)->count())->toBe(1);
});

it('creates a room of an event that already concluded born closed, and the sweep takes it at the subject\'s age', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $competitionId = (string) Str::ulid();
    $matchId = (string) Str::ulid();
    roomsFreshRegistry(
        roomsFakeSubjectType(RoomSubjectKind::Competition, 'competition', [$competitionId], new ArrayObject, eventId: $eventId, retentionDays: 30),
        roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject, eventId: $eventId, retentionDays: 90),
    );

    eventRoomsAnnounce($brand->getKey(), $eventId);
    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));

    $competition = app(RoomResolver::class)->ensure(RoomSubjectKind::Competition, $competitionId, $brand->getKey());
    $match = app(RoomResolver::class)->ensure(RoomSubjectKind::MatchRoom, $matchId, $brand->getKey());

    expect($competition?->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00')
        ->and($match?->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00');

    $competitionLine = Message::factory()->for($competition)->create();
    $matchLine = Message::factory()->for($match)->create();
    $concluded = CarbonImmutable::parse('2026-10-18T20:00:00Z');

    CarbonImmutable::setTestNow($concluded->addDays(29));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($competitionLine->id)->exists())->toBeTrue();

    CarbonImmutable::setTestNow($concluded->addDays(31));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($competitionLine->id)->exists())->toBeFalse()
        ->and(Message::withoutBrandScope()->whereKey($matchLine->id)->exists())->toBeTrue();

    CarbonImmutable::setTestNow($concluded->addDays(90));
    $this->artisan('community:sweep-rooms')->assertSuccessful();

    expect(Message::withoutBrandScope()->whereKey($matchLine->id)->exists())->toBeFalse();
});

it('creates a room of a running event open', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $competitionId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::Competition, 'competition', [$competitionId], new ArrayObject, eventId: $eventId, retentionDays: 30));
    eventRoomsAnnounce($brand->getKey(), $eventId);

    $room = app(RoomResolver::class)->ensure(RoomSubjectKind::Competition, $competitionId, $brand->getKey());

    expect($room)->not->toBeNull()
        ->and($room->closed_at)->toBeNull();
});

it('answers a forced post to a closed room whose subject ended with room_closed, the composer\'s own sentence', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $matchId = (string) Str::ulid();
    $reader = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(
        RoomSubjectKind::MatchRoom,
        'competition',
        [$matchId],
        new ArrayObject(['read' => [(string) $reader->getKey()]]),
        eventId: $eventId,
    ));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => $eventId]);

    // The match ended; the subject no longer takes lines (read_only) ...
    $room->forceFill(['subject_closed_at' => now()])->save();
    $this->actingAs($reader)->postJson("/live/rooms/match/{$matchId}/messages", ['body' => 'hi'])
        ->assertUnprocessable()
        ->assertJsonPath('cause', 'read_only');

    // ... and once the event closed the room too, closed wins (RoomWriteState).
    $room->forceFill(['closed_at' => now()])->save();
    $this->actingAs($reader)->postJson("/live/rooms/match/{$matchId}/messages", ['body' => 'hi'])
        ->assertUnprocessable()
        ->assertJsonPath('cause', 'room_closed');
});

it('projects an event once, keeps the first ending instant, and lists an event an admission names', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $admittedOnly = (string) Str::ulid();

    eventRoomsAnnounce($brand->getKey(), $eventId);
    eventRoomsAnnounce($brand->getKey(), $eventId);
    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));
    event(new EventCancelled(eventId: $eventId, brandId: $brand->getKey(), reasonCode: 'late', cancelledAt: '2026-10-19T08:00:00+00:00'));
    event(hubAdmitted($brand->getKey(), (string) Str::ulid(), $admittedOnly));

    $rows = EventSummary::withoutBrandScope()->orderBy('closed_at')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->firstWhere('event_id', $eventId)?->closed_at?->toIso8601String())->toBe('2026-10-18T20:00:00+00:00')
        ->and($rows->firstWhere('event_id', $admittedOnly)?->closed_at)->toBeNull();
});
