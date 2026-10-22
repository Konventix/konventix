<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Konventix\Admission\Events\ParticipantHubAccessEnded;
use Konventix\Community\Actions\LeavePresence;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\RecordPresenceBeat;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Community\Presence\PresenceRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Events\ActionAuthorizationDenied;

/**
 * #324 (heartbeat load) and #352 (what the heartbeat answers). Review
 * Focus 1: a person who lost access gets a 404 that tells their open
 * client to leave, and drops off the list at once.
 */
it('reads every member\'s connection with one MGET and no per-member GET', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $room = Room::factory()->create();
    $brandId = $brand->getKey();
    $redis = Redis::connection();
    $now = CarbonImmutable::now()->getTimestamp();
    $ids = array_map(fn (): string => (string) Str::ulid(), range(1, 5));

    try {
        foreach ($ids as $id) {
            $redis->zadd(ConnectionState::roomKey($brandId, $room->id), $now, $id);
            $redis->setex(ConnectionState::connectionKey($brandId, $id), ConnectionState::TTL_SECONDS, 'online:'.$now);
        }

        $commands = [];
        $redis->setEventDispatcher(app('events'));
        $redis->listen(function (CommandExecuted $command) use (&$commands): void {
            $commands[] = strtolower($command->command);
        });

        $state = app(ConnectionState::class)->forRoom($room);

        expect($state)->toHaveCount(5)
            ->and(array_count_values($commands)['mget'] ?? 0)->toBe(1)
            ->and($commands)->not->toContain('get');
    } finally {
        // The hook sits on the shared event dispatcher; take it off again.
        app('events')->forget(CommandExecuted::class);
        $redis->del(ConnectionState::roomKey($brandId, $room->id), ...array_map(fn (string $id): string => ConnectionState::connectionKey($brandId, $id), $ids));
    }
});

it('leaves out a member whose connection key has expired, and one whose last beat is too old', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $room = Room::factory()->create();
    $brandId = $brand->getKey();
    $redis = Redis::connection();
    $now = CarbonImmutable::now()->getTimestamp();
    [$live, $expired, $stale] = array_map(fn (): string => (string) Str::ulid(), range(1, 3));

    try {
        $redis->zadd(ConnectionState::roomKey($brandId, $room->id), $now, $live);
        $redis->zadd(ConnectionState::roomKey($brandId, $room->id), $now, $expired);
        $redis->zadd(ConnectionState::roomKey($brandId, $room->id), $now - ConnectionState::LISTED_SECONDS - 1, $stale);
        $redis->setex(ConnectionState::connectionKey($brandId, $live), ConnectionState::TTL_SECONDS, 'online:'.$now);
        $redis->setex(ConnectionState::connectionKey($brandId, $stale), ConnectionState::TTL_SECONDS, 'online:'.$now);

        expect(app(ConnectionState::class)->forRoom($room))->toBe([$live => ConnectionStatus::Online]);
    } finally {
        $redis->del(ConnectionState::roomKey($brandId, $room->id), ConnectionState::connectionKey($brandId, $live), ConnectionState::connectionKey($brandId, $stale));
    }
});

it('answers the heartbeat with the lists and the live state, and lists a person by ref, never by account id', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    try {
        $beat = $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();
        $room = Room::withoutBrandScope()->sole();
        $ref = PresenceRef::of($room->id, $ada->id);

        expect($beat->json())->toBe([
            'leave' => false,
            'presence' => [['username' => communityLiveHandle($ada), 'status' => 'online', 'checkedIn' => true, 'ref' => $ref]],
            'hub' => [],
            'state' => ['notice' => null, 'mute' => null, 'retryAfterSeconds' => null],
        ])
            ->and($beat->getContent())->not->toContain($ada->id)
            ->and($ref)->toMatch('/^[0-9a-f]{16}$/')
            ->and(PresenceRef::of((string) Str::ulid(), $ada->id))->not->toBe($ref);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada);
    }
});

it('carries the room\'s lock and the viewer\'s mute in the heartbeat answer, so a missed push heals within a beat', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();
        $room = Room::withoutBrandScope()->sole();

        communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid(), 'Raid');
        communityLiveDispatch(MuteParticipant::class, $room, $ada->id, (string) Str::ulid(), 'Spam', null);

        $state = $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk()->json('state');

        expect($state['notice'])->toBe(__('The wall is locked right now. You cannot post at the moment.'))
            ->and($state['mute'])->toContain('Spam')
            ->and($state['retryAfterSeconds'])->toBeNull();
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada);
    }
});

it('tells a person who lost access to leave, takes them off the list, and refuses their next read', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $bob = communityLiveAdmitted($brand, $eventId, 'Bob');
    $presence = route('community.rooms.presence', ['kind' => 'event', 'subject' => $eventId]);

    try {
        $this->actingAs($ada)->postJson($presence, ['status' => 'online'])->assertOk();
        $this->actingAs($bob)->postJson($presence, ['status' => 'online'])->assertOk()->assertJsonCount(2, 'presence');

        $room = Room::withoutBrandScope()->sole();

        // Ada's admission ends (a withdrawn entrant looks the same to the
        // subject type: `canRead` says no).
        event(new ParticipantHubAccessEnded($ada->id, $eventId, $brand->getKey(), 'revoked', now()->toIso8601String()));
        $this->app->forgetScopedInstances();

        $this->actingAs($ada)->postJson($presence, ['status' => 'online'])
            ->assertNotFound()
            ->assertJson(['leave' => true, 'presence' => [], 'hub' => []]);

        $this->actingAs($ada)->getJson('/live/shoutbox/messages?after='.str_repeat('0', 26))->assertNotFound();

        $this->actingAs($bob)->postJson($presence, ['status' => 'online'])->assertOk()
            ->assertJsonCount(1, 'presence')
            ->assertJsonPath('presence.0.username', communityLiveHandle($bob));

        expect(app(ConnectionState::class)->forRoom($room))->not->toHaveKey($ada->id);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada, $bob);
    }
});

it('denies a beat from an account that may not read the room as an audited authorization denial, and writes nothing', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Event::fake([ActionAuthorizationDenied::class]);

    $eventId = (string) Str::ulid();
    $stranger = User::factory()->create();

    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch(RecordPresenceBeat::class, 'event', $eventId, ConnectionStatus::Online))
        ->toThrow(AuthorizationDenied::class)
        // An unknown kind is refused the same way.
        ->and(fn () => app(ActionDispatcher::class)->dispatch(RecordPresenceBeat::class, 'lobby', $eventId, ConnectionStatus::Online))
        ->toThrow(AuthorizationDenied::class);

    Event::assertDispatchedTimes(ActionAuthorizationDenied::class, 2);

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('lets an admitted account beat and leave through the dispatcher', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    $this->actingAs($ada);

    try {
        $beat = app(ActionDispatcher::class)->dispatch(RecordPresenceBeat::class, 'event', $eventId, ConnectionStatus::Online);

        expect($beat->leave)->toBeFalse()
            ->and($beat->presence)->toHaveCount(1);

        app(ActionDispatcher::class)->dispatch(LeavePresence::class, 'event', $eventId);

        expect(app(ConnectionState::class)->forRoom(Room::withoutBrandScope()->sole()))->toBe([]);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada);
    }
});

it('takes only the leaving person off the list and leaves every other member untouched', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $bob = communityLiveAdmitted($brand, $eventId, 'Bob');

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();
        $this->actingAs($bob)->postJson('/live/shoutbox/presence', ['status' => 'away'])->assertOk();

        $this->actingAs($ada);
        app(ActionDispatcher::class)->dispatch(LeavePresence::class, 'event', $eventId);

        $room = Room::withoutBrandScope()->sole();

        expect(app(ConnectionState::class)->forRoom($room))->toBe([$bob->id => ConnectionStatus::Away])
            ->and(Redis::connection()->exists(ConnectionState::connectionKey($brand->getKey(), $bob->id)))->toBe(1);
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada, $bob);
    }
});

it('does not list a person whose last beat is older than the listing window', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');
    $bob = communityLiveAdmitted($brand, $eventId, 'Bob');

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();

        $this->travel(ConnectionState::LISTED_SECONDS + 1)->seconds();

        $this->actingAs($bob)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk()
            ->assertJsonCount(1, 'presence')
            ->assertJsonPath('presence.0.username', communityLiveHandle($bob));
    } finally {
        $this->travelBack();
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada, $bob);
    }
});

it('throttles the heartbeat to six a minute per account', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    try {
        for ($beat = 1; $beat <= 6; $beat++) {
            $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();
        }

        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada);
    }
});

it('keeps a moderator who may read the room without being admitted, and tells them it is read-only', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    // The room exists (somebody admitted opened it): a moderator reads it, but
    // never makes one appear (final review C1, `EventRoomCreationTest`).
    $eventId = (string) Str::ulid();
    Room::factory()->create(['subject_id' => $eventId]);
    $moderator = roomsGrant(User::factory()->create(), $brand->getKey(), Permission::ModerateCommunity->value);

    try {
        $this->actingAs($moderator)
            ->postJson(route('community.rooms.presence', ['kind' => 'event', 'subject' => $eventId]), ['status' => 'online'])
            ->assertOk()
            ->assertJsonPath('leave', false)
            ->assertJsonPath('state.notice', __('This chat is read-only.'));
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $moderator);
    }
});

it('says read-only, not closed, for a room whose subject ended, and closed once the retention clock runs', function (): void {
    if (! communityLiveRedisReachable()) {
        $this->markTestSkipped('Redis is not reachable from this test process.');
    }

    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    try {
        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk();
        $room = Room::withoutBrandScope()->sole();

        $room->forceFill(['subject_closed_at' => now()])->save();

        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk()
            ->assertJsonPath('state.notice', __('This chat is read-only.'));

        $room->forceFill(['closed_at' => now()])->save();

        $this->actingAs($ada)->postJson('/live/shoutbox/presence', ['status' => 'online'])->assertOk()
            ->assertJsonPath('state.notice', __('The wall for this event has closed. You cannot post here any more.'));
    } finally {
        communityLiveRedisCleanup($brand->getKey(), Room::withoutBrandScope()->first(), $ada);
    }
});

it('never creates a room when somebody leaves, on either route', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $ada = communityLiveAdmitted($brand, $eventId, 'Ada');

    $this->actingAs($ada)->deleteJson(route('community.rooms.presence.leave', ['kind' => 'event', 'subject' => $eventId]))
        ->assertNoContent();
    $this->actingAs($ada)->deleteJson('/live/shoutbox/presence')->assertNoContent();
    $this->actingAs($ada)->deleteJson(route('community.rooms.presence.leave', ['kind' => 'match', 'subject' => (string) Str::ulid()]))
        ->assertNoContent();

    expect(Room::withoutBrandScope()->count())->toBe(0);
});

it('answers 404 leave on both routes for an unknown room and for a shoutbox without a running event', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->postJson(route('community.rooms.presence', ['kind' => 'match', 'subject' => (string) Str::ulid()]), ['status' => 'online'])
        ->assertNotFound()
        ->assertJson(['leave' => true, 'presence' => [], 'hub' => []]);

    $this->actingAs($stranger)->postJson('/live/shoutbox/presence', ['status' => 'online'])
        ->assertNotFound()
        ->assertJson(['leave' => true]);

    expect(Room::withoutBrandScope()->count())->toBe(0);
});
