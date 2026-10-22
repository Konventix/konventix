<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Events\ParticipantHubAccessEnded;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Community\Presence\PresenceRef;
use Konventix\Identity\Models\User;

/**
 * #352: who is here changes on screen without a reload, and the people on
 * the hub page are listed as their own group. The wire payload never carries
 * an account id (ADR-0064): a row is keyed by `ref`.
 */
it('broadcasts presence.changed on join, status change and leave, and not on a repeated beat', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $spy = communityLiveSpy();

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        $room = Room::withoutBrandScope()->sole();
        $ref = PresenceRef::of($room->id, $ada->id);

        expect($spy->named('presence.changed'))->toHaveCount(1)
            ->and($spy->named('presence.changed')[0]['channels'])->toBe(['private-'.RoomChannel::nameFor($room->id)])
            ->and($spy->named('presence.changed')[0]['payload'])->toBe([
                'roomId' => $room->id,
                'change' => 'joined',
                'group' => 'room',
                'ref' => $ref,
                'person' => ['username' => communityLiveHandle($ada), 'status' => 'online', 'checkedIn' => true, 'ref' => $ref],
            ])
            ->and(json_encode($spy->sent))->not->toContain($ada->id);

        // The same status again is a refresh, not a change.
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        expect($spy->named('presence.changed'))->toHaveCount(1);

        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'away'])->assertOk();

        expect($spy->named('presence.changed'))->toHaveCount(2)
            ->and($spy->named('presence.changed')[1]['payload']['change'])->toBe('status')
            ->and($spy->named('presence.changed')[1]['payload']['person']['status'])->toBe('away');

        $this->actingAs($ada)->deleteJson('/live/shoutbox/presence')->assertNoContent();

        expect($spy->named('presence.changed'))->toHaveCount(3)
            ->and($spy->named('presence.changed')[2]['payload'])->toBe([
                'roomId' => $room->id,
                'change' => 'left',
                'group' => 'room',
                'ref' => $ref,
                'person' => null,
            ]);

        // Leaving twice is not a second leave.
        $this->actingAs($ada)->deleteJson('/live/shoutbox/presence')->assertNoContent();

        expect($spy->named('presence.changed'))->toHaveCount(3);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada);
    }
});

it('does not create a room when somebody leaves one that was never opened', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    $this->actingAs($ada)
        ->deleteJson(route('community.rooms.presence.leave', ['kind' => 'event', 'subject' => $eventId]))
        ->assertNoContent();

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('lists the people on the hub as their own group, and moves them to the room when they open it', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $bob = communityLiveAdmitted($brand, $eventId, 'Bob');
    $spy = communityLiveSpy();

    try {
        // Ada is on /live: the hub card beats with scope hub.
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online', 'scope' => 'hub'])->assertOk();

        $room = Room::withoutBrandScope()->sole();

        expect($spy->named('presence.changed')[0]['payload'])->toMatchArray(['change' => 'joined', 'group' => 'hub']);

        // Bob opens the room: she is in the hub group, not in the room's.
        $beat = $this->actingAs($bob)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        expect(array_column($beat->json('presence'), 'username'))->toBe([communityLiveHandle($bob)])
            ->and(array_column($beat->json('hub'), 'username'))->toBe([communityLiveHandle($ada)]);

        // She opens the room too: one row, in the room's group.
        $beat = $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        expect(array_column($beat->json('presence'), 'username'))->toBe([communityLiveHandle($ada), communityLiveHandle($bob)])
            ->and($beat->json('hub'))->toBe([]);

        // Leaving the hub scope removes her hub entry only.
        $this->actingAs($ada)->deleteJson('/live/shoutbox/presence?scope=hub')->assertNoContent();

        expect($spy->named('presence.changed')[array_key_last($spy->named('presence.changed'))]['payload'])
            ->toMatchArray(['change' => 'left', 'group' => 'hub'])
            ->and(app(ConnectionState::class)->forRoom($room))->toHaveKey($ada->id)
            ->and(app(ConnectionState::class)->forHub($room))->toBe([]);
    } finally {
        $room = Room::withoutBrandScope()->first();
        communityLiveRedisCleanup($brand->getKey(), $room, $ada, $bob);
    }
});

it('rejects an unknown scope', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $ada = communityLiveAdmitted($brand, (string) Str::ulid(), 'Ada');

    $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online', 'scope' => 'lobby'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('scope');
});

it('broadcasts a leave for a person who lost access and keeps their ref out of the list', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $presence = route('community.rooms.presence', ['kind' => 'event', 'subject' => $eventId]);
    $spy = communityLiveSpy();

    try {
        $this->actingAs($ada)->postJson($presence, ['status' => 'online'])->assertOk();

        event(new ParticipantHubAccessEnded($ada->id, $eventId, $brand->getKey(), 'revoked', now()->toIso8601String()));
        $this->app->forgetScopedInstances();

        $this->actingAs($ada)->postJson($presence, ['status' => 'online'])->assertNotFound();

        $changes = array_column(array_column($spy->named('presence.changed'), 'payload'), 'change');

        expect($changes)->toBe(['joined', 'left']);

        // Her ref is gone from what the next person to beat is shown.
        $bob = communityLiveAdmitted($brand, $eventId, 'Bob');
        $beat = $this->actingAs($bob)->postJson($presence, ['status' => 'online'])->assertOk();

        expect(array_column($beat->json('presence'), 'username'))->toBe([communityLiveHandle($bob)])
            ->and($beat->json('hub'))->toBe([])
            ->and(json_encode($beat->json()))->not->toContain(PresenceRef::of(Room::withoutBrandScope()->sole()->id, $ada->id));
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada, ...(isset($bob) ? [$bob] : []));
    }
});

it('never lists hub visitors in a match room: a hub beat there is a room beat', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    ['match' => $match, 'sides' => $sides] = chatBridgeMatch($brand);
    $spy = communityLiveSpy();
    $room = null;

    try {
        $beat = $this->actingAs($sides[1])->postJson(
            route('community.rooms.presence', ['kind' => 'match', 'subject' => $match->getKey()]),
            ['status' => 'online', 'scope' => 'hub'],
        )->assertOk();

        $room = Room::withoutBrandScope()->sole();

        expect($beat->json('hub'))->toBe([])
            ->and($beat->json('presence'))->toHaveCount(1)
            ->and($beat->json('presence.0.ref'))->toBe(PresenceRef::of($room->id, $sides[1]->id))
            ->and(app(ConnectionState::class)->forHub($room))->toBe([])
            ->and(app(ConnectionState::class)->forRoom($room))->toHaveKey($sides[1]->id)
            ->and($spy->named('presence.changed'))->toHaveCount(1)
            ->and($spy->named('presence.changed')[0]['payload'])->toMatchArray(['change' => 'joined', 'group' => 'room']);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), $room, $sides[1]);
    }
});

it('refuses a hub beat from an account that is not admitted and lists nobody on the hub', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $stranger = User::factory()->create();
    $spy = communityLiveSpy();
    $presence = route('community.rooms.presence', ['kind' => 'event', 'subject' => $eventId]);
    $room = null;

    try {
        // The room exists because somebody admitted opened it.
        $this->actingAs($ada)->postJson($presence, ['status' => 'online'])->assertOk();
        $room = Room::withoutBrandScope()->sole();
        $joined = count($spy->named('presence.changed'));

        $this->actingAs($stranger)->postJson($presence, ['status' => 'online', 'scope' => 'hub'])
            ->assertNotFound()
            ->assertJsonPath('leave', true);

        expect(app(ConnectionState::class)->forHub($room))->toBe([])
            ->and(count($spy->named('presence.changed')))->toBe($joined);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), $room, $ada, $stranger);
    }
});

it('drops a person from the hub group when they open the room, and a hub beat from the room does not list them again', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $spy = communityLiveSpy();
    $room = null;

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online', 'scope' => 'hub'])->assertOk();
        $room = Room::withoutBrandScope()->sole();

        expect(app(ConnectionState::class)->forHub($room))->toHaveKey($ada->id);

        // Opening the room moves her: a room join and a hub leave, no ghost row left behind.
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        $changes = array_map(
            static fn (array $message): string => $message['payload']['group'].':'.$message['payload']['change'],
            $spy->named('presence.changed'),
        );

        expect($changes)->toBe(['hub:joined', 'room:joined', 'hub:left'])
            ->and(app(ConnectionState::class)->forHub($room))->toBe([]);

        // A hub beat from a second tab while she is in the room neither lists her on the hub nor announces it.
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online', 'scope' => 'hub'])->assertOk();

        expect(app(ConnectionState::class)->forHub($room))->toBe([])
            ->and($spy->named('presence.changed'))->toHaveCount(3);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), $room, $ada);
    }
});
