<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\Community\Events\MatchRoomMessagePosted;

/**
 * Community announces a web line of a match room to GameOps (spec A3.4,
 * A4.2): handle, staff flag, text — and nothing for other rooms or other
 * sources.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    ['match' => $this->match, 'sides' => $this->sides, 'competition' => $this->competition] = chatBridgeMatch($this->brand);
    Event::fake([MatchRoomMessagePosted::class, CompetitionRoomMessagePosted::class]);
});

it('announces a side member\'s line with their handle', function (): void {
    $this->actingAs($this->sides[1])
        ->postJson("/live/rooms/match/{$this->match->id}/messages", ['body' => 'gg wp'])
        ->assertSuccessful();

    Event::assertDispatched(MatchRoomMessagePosted::class, fn (MatchRoomMessagePosted $event): bool => $event->matchId === $this->match->id
        && $event->brandId === $this->match->brand_id
        && $event->authorHandle === $this->sides[1]->username
        && $event->isStaff === false
        && $event->body === 'gg wp');
});

it('marks a line of the tournament desk as staff', function (): void {
    $desk = chatBridgeStaff($this->brand);

    $this->actingAs($desk)
        ->postJson("/live/rooms/match/{$this->match->id}/messages", ['body' => 'start in 5'])
        ->assertSuccessful();

    Event::assertDispatched(MatchRoomMessagePosted::class, fn (MatchRoomMessagePosted $event): bool => $event->isStaff && $event->authorHandle === $desk->username);
});

it('announces nothing for a competition room', function (): void {
    $this->actingAs($this->sides[1])
        ->postJson("/live/rooms/competition/{$this->competition->id}/messages", ['body' => 'hello all'])
        ->assertSuccessful();

    Event::assertNotDispatched(MatchRoomMessagePosted::class);
});

it('announces a competition room line, with handle and staff flag, as the sibling event (#760)', function (): void {
    $this->actingAs($this->sides[1])
        ->postJson("/live/rooms/competition/{$this->competition->id}/messages", ['body' => 'hello all'])
        ->assertSuccessful();

    Event::assertDispatched(CompetitionRoomMessagePosted::class, fn (CompetitionRoomMessagePosted $event): bool => $event->competitionId === $this->competition->id
        && $event->brandId === $this->competition->brand_id
        && $event->authorHandle === $this->sides[1]->username
        && $event->isStaff === false
        && $event->body === 'hello all');
});

it('announces nothing for an event room', function (): void {
    $this->actingAs($this->sides[1])
        ->postJson('/live/rooms/event/'.$this->competition->event_id.'/messages', ['body' => 'hello event']);

    Event::assertNotDispatched(CompetitionRoomMessagePosted::class);
});
