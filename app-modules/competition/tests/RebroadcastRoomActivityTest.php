<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Community\Events\RoomActivityPinged;
use Konventix\Competition\Desk\Events\DeskRoomChanged;

/**
 * Community's "room changed" ping reaches the desk of the competition the
 * room belongs to, and only within the ping's own brand (spec A7.2, #429): a
 * ping naming another brand's id for a subject finds nothing.
 */
beforeEach(function (): void {
    $this->travelTo('2026-11-21 19:00:00');
    $this->brand = $this->withBrand();
});

it('rebroadcasts a match room ping to its competition\'s desk', function (): void {
    ['match' => $match, 'competition' => $competition] = serverResultMatch($this->brand);
    Event::fake([DeskRoomChanged::class]);

    event(new RoomActivityPinged('01JROOM00000000000000000000', $match->brand_id, 'match', $match->id, '2026-11-21T19:00:00+00:00'));

    Event::assertDispatched(DeskRoomChanged::class, fn (DeskRoomChanged $event): bool => $event->competitionId === $competition->id);
});

it('ignores a ping that names the match under another brand', function (): void {
    ['match' => $match] = serverResultMatch($this->brand);
    Event::fake([DeskRoomChanged::class]);

    event(new RoomActivityPinged('01JROOM00000000000000000000', (string) Str::ulid(), 'match', $match->id, '2026-11-21T19:00:00+00:00'));

    Event::assertNotDispatched(DeskRoomChanged::class);
});

it('ignores a competition room ping under another brand', function (): void {
    ['competition' => $competition] = serverResultMatch($this->brand);
    Event::fake([DeskRoomChanged::class]);

    event(new RoomActivityPinged('01JROOM00000000000000000000', (string) Str::ulid(), 'competition', $competition->id, '2026-11-21T19:00:00+00:00'));

    Event::assertNotDispatched(DeskRoomChanged::class);
});
