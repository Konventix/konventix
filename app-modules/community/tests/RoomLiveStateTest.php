<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\UnlockRoom;
use Konventix\Community\Actions\UnmuteParticipant;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Enums\ShoutboxRefusal;
use Konventix\Community\Events\MuteChanged;
use Konventix\Community\Events\RoomStateChanged;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Rooms\RoomWriteState;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Realtime\BrandBroadcasting;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

// #352 / #324: lock, unlock, close, reopen and mute changes reach open
// clients instead of waiting for the next post or a reload (spec A5).
//
// The wire payloads are pinned exactly: `notice` is the refusal now in
// force (the client turns it into its own sentence), and the moderator's
// lock reason and mute reason never travel on the room channel.

/**
 * Stands in for Reverb being down. Prefixed `communityLive*`: classes in a
 * test file are process-global across every module's suite
 * (.ai/rules/tests.md).
 */
final class CommunityLiveUnreachableBroadcaster implements Broadcaster
{
    public function auth($request)
    {
        return null;
    }

    public function validAuthenticationResponse($request, $result)
    {
        return null;
    }

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        throw new BroadcastException('Reverb is unreachable.');
    }
}

function communityLiveUnreachable(): void
{
    Broadcast::extend('community-live-unreachable', fn (): CommunityLiveUnreachableBroadcaster => new CommunityLiveUnreachableBroadcaster);

    config([
        'broadcasting.connections.community-live-unreachable' => ['driver' => 'community-live-unreachable'],
        'broadcasting.default' => 'community-live-unreachable',
    ]);
}

it('pushes room.locked and room.unlocked on the room channel, without the lock reason', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $spy = communityLiveSpy();

    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid(), 'Raid aus dem Nachbarserver');
    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid(), 'Second click changes nothing');
    communityLiveDispatch(UnlockRoom::class, $room);

    $at = $spy->sent[0]['payload']['at'] ?? '';

    expect($spy->sent)->toHaveCount(2)
        ->and($spy->sent[0]['channels'])->toBe(['private-'.RoomChannel::nameFor($room->id)])
        ->and($spy->sent[0]['event'])->toBe('room.locked')
        ->and($spy->sent[0]['payload'])->toBe([
            'roomId' => $room->id,
            'state' => 'locked',
            'notice' => 'room_locked',
            'at' => $at,
        ])
        ->and($spy->sent[1]['event'])->toBe('room.unlocked')
        ->and($spy->sent[1]['payload']['state'])->toBe('unlocked')
        ->and($spy->sent[1]['payload']['notice'])->toBeNull()
        ->and(json_encode($spy->sent))->not->toContain('Raid');
});

it('pushes room.closed when the event concludes and room.reopened when the clock is cleared', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $spy = communityLiveSpy();

    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));

    expect($spy->named('room.closed'))->toHaveCount(1)
        ->and($spy->named('room.closed')[0]['payload'])->toMatchArray([
            'roomId' => $room->id,
            'state' => 'closed',
            'notice' => 'room_closed',
        ]);

    $room->refresh()->forceFill(['closed_at' => null])->save();

    expect($spy->named('room.reopened'))->toHaveCount(1)
        ->and($spy->named('room.reopened')[0]['payload'])->toMatchArray(['state' => 'reopened', 'notice' => null])
        ->and($spy->sent)->toHaveCount(2);
});

it('says the room is still locked when a locked room reopens', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create(['locked_at' => now(), 'closed_at' => now()]);
    $spy = communityLiveSpy();

    $room->forceFill(['closed_at' => null])->save();

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['event'])->toBe('room.reopened')
        ->and($spy->sent[0]['payload']['notice'])->toBe('room_locked');
});

it('sends nothing for a change that is not a lock or a close', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $spy = communityLiveSpy();

    $room->touch();

    expect($spy->sent)->toBe([]);
});

it('holds the room event until the caller\'s own transaction commits', function (): void {
    $this->activateModule('community', $this->withBrand());
    Event::fake([RoomStateChanged::class]);

    $room = Room::factory()->create();

    DB::transaction(function () use ($room): void {
        communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid());

        Event::assertNotDispatched(RoomStateChanged::class);
    });

    Event::assertDispatchedTimes(RoomStateChanged::class, 1);
});

// The desk locks on the operator admin host, where no brand is resolved,
// and an Octane worker may still hold another brand's Reverb credentials.
it('signs a room change made without a resolved brand with the room brand\'s reverb app', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $room = Room::factory()->create();

    app(BrandBroadcasting::class)->useBrand(Brand::factory()->create());
    app(BrandContext::class)->forget();

    $spy = communityLiveSpy();

    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid());

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['appId'])->toBe($brand->getKey())
        ->and($spy->sent[0]['key'])->toBe($brand->reverb_app_key);
});

it('treats subject_closed_at as the other clock: closed when it is set, still closed while either is set, reopened when both are clear', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $spy = communityLiveSpy();

    $room->forceFill(['subject_closed_at' => now()])->save();

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['event'])->toBe('room.closed')
        // The subject ending alone is read-only; only the retention clock says closed.
        ->and($spy->sent[0]['payload']['notice'])->toBe('read_only');

    // The retention clock starting while the subject has already ended
    // changes nothing the room's readers can see.
    $room->forceFill(['closed_at' => now()])->save();
    $room->forceFill(['subject_closed_at' => null])->save();

    expect($spy->sent)->toHaveCount(1);

    $room->forceFill(['closed_at' => null])->save();

    expect($spy->sent)->toHaveCount(2)
        ->and($spy->sent[1]['event'])->toBe('room.reopened')
        ->and($spy->sent[1]['payload']['notice'])->toBeNull();
});

// Slice 2's listeners own the state change; this slice owns the push. One
// push per transition, from the observer alone: a second one would mean
// a slice 2 listener also dispatches `room.*` itself.
it('pushes room.closed when a match finishes or is cancelled and room.reopened when it is scheduled again', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    $competitionId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);
    $spy = communityLiveSpy();

    event(new MatchFinished($matchId, $competitionId, $brand->getKey(), null, [], now()->toIso8601String()));

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['event'])->toBe('room.closed')
        ->and($spy->sent[0]['channels'])->toBe(['private-'.RoomChannel::nameFor($room->id)])
        // The retention clock is the event's, not the match's.
        ->and($room->refresh()->subject_closed_at)->not->toBeNull()
        ->and($room->closed_at)->toBeNull();

    event(new MatchScheduled(
        matchId: $matchId,
        competitionId: $competitionId,
        eventId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        gameId: null,
        gameMode: null,
        round: 1,
        scheduledAt: now()->toIso8601String(),
        entrantIds: [],
    ));

    expect($spy->sent)->toHaveCount(2)
        ->and($spy->sent[1]['event'])->toBe('room.reopened')
        ->and($spy->sent[1]['payload']['notice'])->toBeNull()
        ->and($room->refresh()->subject_closed_at)->toBeNull();

    event(new MatchCancelled($matchId, $competitionId, $brand->getKey(), 'forfeit', now()->toIso8601String()));

    expect($spy->sent)->toHaveCount(3)
        ->and($spy->sent[2]['event'])->toBe('room.closed')
        ->and($room->refresh()->subject_closed_at)->not->toBeNull()
        ->and($room->closed_at)->toBeNull();
});

it('pushes room.mute.changed to the muted person\'s own user channel, with the reason they are owed', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $userId = (string) Str::ulid();
    $spy = communityLiveSpy();

    $mute = communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Spam im Chat', 10);

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['channels'])->toBe(['private-Konventix.Identity.Models.User.'.$userId])
        ->and($spy->sent[0]['event'])->toBe('room.mute.changed')
        ->and($spy->sent[0]['payload'])->toBe([
            'roomId' => $room->id,
            'muted' => true,
            'reason' => 'Spam im Chat',
            'expiresAt' => $mute->refresh()->expires_at?->toIso8601String(),
        ]);
});

it('pushes the lift as muted false, and nothing when there was nothing to lift', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $userId = (string) Str::ulid();

    communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Spam', null);
    $spy = communityLiveSpy();

    communityLiveDispatch(UnmuteParticipant::class, $room, $userId);
    communityLiveDispatch(UnmuteParticipant::class, $room, $userId);

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['payload'])->toBe([
            'roomId' => $room->id,
            'muted' => false,
            'reason' => null,
            'expiresAt' => null,
        ]);
});

it('reports the strongest mute still in force when a shorter one is added', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $userId = (string) Str::ulid();
    $moderator = (string) Str::ulid();

    communityLiveDispatch(MuteParticipant::class, $room, $userId, $moderator, 'Rest of the event', null);
    $spy = communityLiveSpy();

    communityLiveDispatch(MuteParticipant::class, $room, $userId, $moderator, 'Five minutes', 5);

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['payload']['muted'])->toBeTrue()
        ->and($spy->sent[0]['payload']['reason'])->toBe('Rest of the event')
        ->and($spy->sent[0]['payload']['expiresAt'])->toBeNull();
});

it('keeps the mute reason out of the domain event and off the room channel', function (): void {
    $this->activateModule('community', $this->withBrand());
    Event::fake([MuteChanged::class]);

    $room = Room::factory()->create();
    $userId = (string) Str::ulid();

    DB::transaction(function () use ($room, $userId): void {
        communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Nicht für alle sichtbar', 10);

        Event::assertNotDispatched(MuteChanged::class);
    });

    Event::assertDispatchedTimes(MuteChanged::class, 1);

    $parameters = array_map(
        fn (ReflectionParameter $parameter): string => $parameter->getName(),
        (new ReflectionClass(MuteChanged::class))->getConstructor()?->getParameters() ?? [],
    );

    expect($parameters)->toBe(['roomId', 'brandId', 'userId', 'changedAt']);
});

// The close listener runs inside the event's closing transaction and the
// match listeners in afterCommit callbacks: a Reverb outage must reach
// neither (S15, controller ruling).
it('keeps the lock, the close and the mute when Reverb is down, and reports each failure', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Exceptions::fake();
    communityLiveUnreachable();

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $userId = (string) Str::ulid();

    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid());
    DB::transaction(fn () => event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00')));
    communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Spam', 10);

    $room->refresh();

    expect($room->locked_at)->not->toBeNull()
        ->and($room->closed_at)->not->toBeNull()
        ->and(RoomMute::query()->where('room_id', $room->id)->count())->toBe(1);

    Exceptions::assertReported(BroadcastException::class);
});

it('counts the room pushes under the room brand, sent and failed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $room = Room::factory()->create();

    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid());
    communityLiveUnreachable();
    Exceptions::fake();
    communityLiveDispatch(UnlockRoom::class, $room);

    $slug = BrandSlugs::of($brand->getKey());
    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect($rendered)
        ->toContain('konventix_community_shoutbox_broadcasts_total{brand="'.$slug.'",kind="event",outcome="sent"} 1')
        ->toContain('konventix_community_shoutbox_broadcasts_total{brand="'.$slug.'",kind="event",outcome="failed"} 1');
});

it('labels the room pushes with the room\'s kind (#428)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom]);

    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid());

    $slug = BrandSlugs::of($brand->getKey());
    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect($rendered)
        ->toContain('konventix_community_shoutbox_broadcasts_total{brand="'.$slug.'",kind="match",outcome="sent"} 1')
        ->not->toContain('kind="event"');
});

// One answer to "what stops this viewer writing" for the push, the heartbeat
// and the snapshot (S15-7); the observer asks it without a viewer.
it('names what stops a writer: closed by the retention clock, then an ended subject (read-only), then locked, then a viewer who may not write', function (): void {
    $this->activateModule('community', $this->withBrand());

    $open = Room::factory()->create();
    $locked = Room::factory()->create(['locked_at' => now()]);
    $closed = Room::factory()->create(['closed_at' => now(), 'locked_at' => now()]);
    $subjectClosed = Room::factory()->create();
    $subjectClosed->forceFill(['subject_closed_at' => now()]);
    $endedAndLocked = Room::factory()->create(['locked_at' => now()]);
    $endedAndLocked->forceFill(['subject_closed_at' => now()]);
    $endedAndClosed = Room::factory()->create(['closed_at' => now()]);
    $endedAndClosed->forceFill(['subject_closed_at' => now()]);

    expect(RoomWriteState::refusal($open))->toBeNull()
        ->and(RoomWriteState::refusal($open, canWrite: false))->toBe(ShoutboxRefusal::ReadOnly)
        ->and(RoomWriteState::refusal($locked, canWrite: false))->toBe(ShoutboxRefusal::RoomLocked)
        ->and(RoomWriteState::refusal($closed))->toBe(ShoutboxRefusal::RoomClosed)
        ->and(RoomWriteState::refusal($subjectClosed, canWrite: false))->toBe(ShoutboxRefusal::ReadOnly)
        ->and(RoomWriteState::refusal($subjectClosed))->toBe(ShoutboxRefusal::ReadOnly)
        // An ended subject outranks a lock (controller ruling, 0.21.0): the match is over whatever the desk did to the wall.
        ->and(RoomWriteState::refusal($endedAndLocked))->toBe(ShoutboxRefusal::ReadOnly)
        ->and(RoomWriteState::refusal($endedAndClosed))->toBe(ShoutboxRefusal::RoomClosed)
        ->and(RoomWriteState::isClosed($subjectClosed))->toBeTrue()
        ->and(RoomWriteState::isClosed($open))->toBeFalse();
});

it('pushes a lock on a room whose subject has ended with the notice that still holds', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create(['subject_closed_at' => now()]);
    $spy = communityLiveSpy();

    communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid());

    expect($spy->sent)->toHaveCount(1)
        ->and($spy->sent[0]['event'])->toBe('room.locked')
        ->and($spy->sent[0]['payload']['notice'])->toBe('read_only');
});

// The desk's Action may run inside a larger transaction; if that rolls
// back, nothing it described happened and nothing may have been pushed.
it('sends no push for a lock, an unlock or a mute whose outer transaction rolls back', function (): void {
    $this->activateModule('community', $this->withBrand());
    $room = Room::factory()->create();
    $userId = (string) Str::ulid();
    $spy = communityLiveSpy();

    foreach ([
        fn () => communityLiveDispatch(LockRoom::class, $room, (string) Str::ulid()),
        fn () => communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Spam', 10),
    ] as $act) {
        try {
            DB::transaction(function () use ($act): void {
                $act();

                throw new RuntimeException('the desk failed after the action');
            });
        } catch (RuntimeException) {
            // expected
        }
    }

    expect($spy->sent)->toBe([])
        ->and($room->refresh()->locked_at)->toBeNull()
        ->and(RoomMute::query()->where('room_id', $room->id)->count())->toBe(0);
});

// A mute lifted on the operator admin host, with another brand's Reverb
// credentials still on the worker, must still reach the room's own app.
it('signs a mute change made without a resolved brand with the room brand\'s reverb app', function (): void {
    $brand = $this->withBrand();
    $room = Room::factory()->create();
    $userId = (string) Str::ulid();

    app(BrandBroadcasting::class)->useBrand(Brand::factory()->create());
    app(BrandContext::class)->forget();

    $spy = communityLiveSpy();

    communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Spam', 10);
    communityLiveDispatch(UnmuteParticipant::class, $room, $userId);

    expect($spy->sent)->toHaveCount(2)
        ->and($spy->sent[0]['appId'])->toBe($brand->getKey())
        ->and($spy->sent[0]['key'])->toBe($brand->reverb_app_key)
        ->and($spy->sent[1]['appId'])->toBe($brand->getKey());
});

// The unlock and mute Actions dispatch inside DB::afterCommit, where a
// listener that throws would surface to the desk that already committed.
it('does not let a failing listener turn a committed mute or lift into an error', function (): void {
    $this->activateModule('community', $this->withBrand());
    Exceptions::fake();
    Event::listen(MuteChanged::class, function (): void {
        throw new RuntimeException('a listener broke');
    });

    $room = Room::factory()->create();
    $userId = (string) Str::ulid();

    communityLiveDispatch(MuteParticipant::class, $room, $userId, (string) Str::ulid(), 'Spam', 10);
    $lifted = communityLiveDispatch(UnmuteParticipant::class, $room, $userId);

    expect($lifted)->toBe(1)
        ->and(RoomMute::query()->where('room_id', $room->id)->count())->toBe(1);

    Exceptions::assertReported(RuntimeException::class);
});

it('saves a close but pushes nothing for a brand whose community module is off (S3c L2)', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $spy = communityLiveSpy();

    event(new EventConcluded(eventId: $eventId, brandId: $brand->getKey(), concludedAt: '2026-10-18T20:00:00+00:00'));

    expect($room->refresh()->closed_at)->not->toBeNull()
        ->and($spy->sent)->toBe([]);
});
