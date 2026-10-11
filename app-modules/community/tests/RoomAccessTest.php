<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Enums\Permission;
use Konventix\Community\Events\ShoutboxMessagePosted;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Community\Rooms\RoomAccess;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * ADR-0078 / spec A3.1: every Community entry point asks the subject's
 * module through the registry, and a kind nobody answers for, a module
 * that is off, or a subject that is gone is a refusal for everyone —
 * moderators included (#324's hard gate).
 */
function roomAccessCannotEnter(User $user, Room $room): void
{
    test()->actingAs($user);

    expect((new RoomChannel)->join($user, $room->id))->toBeFalse()
        ->and(app(RoomAccess::class)->mayRead($user, $room))->toBeFalse()
        ->and(app(RoomAccess::class)->mayWrite($user, $room))->toBeFalse()
        ->and(app(RoomAccess::class)->mayModerate($user, $room))->toBeFalse()
        ->and(fn () => app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))->query(RoomMessagesQuery::class, $room))
        ->toThrow(AuthorizationDenied::class);
}

it('keeps the event room rule: the admitted read and write, a moderator reads and moderates only, a stranger nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $moderator = roomsGrant(User::factory()->create(), $brand->getKey(), Permission::ModerateCommunity->value);
    $stranger = User::factory()->create();
    $access = app(RoomAccess::class);

    $this->actingAs($member);
    expect($access->mayRead($member, $room))->toBeTrue()
        ->and($access->mayWrite($member, $room))->toBeTrue()
        ->and($access->mayModerate($member, $room))->toBeFalse();

    $this->actingAs($moderator);
    expect($access->mayRead($moderator, $room))->toBeTrue()
        ->and($access->mayWrite($moderator, $room))->toBeFalse()
        ->and($access->mayModerate($moderator, $room))->toBeTrue();

    $this->actingAs($stranger);
    expect($access->mayRead($stranger, $room))->toBeFalse();
});

it('refuses everyone, moderators included, in a room whose kind nobody registered (#324)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    roomsFreshRegistry();

    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom]);
    $moderator = roomsGrant(User::factory()->create(), $brand->getKey(), Permission::ModerateCommunity->value);

    // The refusal below is the gate's, not a missing permission's.
    expect(Gate::forUser($moderator)->allows(Permission::ModerateCommunity->value))->toBeTrue();

    roomAccessCannotEnter($moderator, $room);
});

it('refuses everyone, moderators included, in a room whose kind\'s module is off for the brand, and lets the readers in once it is on', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $matchId = (string) Str::ulid();
    $reader = User::factory()->create();
    $moderator = roomsGrant(User::factory()->create(), $brand->getKey(), Permission::ModerateCommunity->value);
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject([
        'read' => [$reader->id], 'write' => [$reader->id],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);

    // The refusal below is the module gate's, not a missing permission's.
    expect(Gate::forUser($moderator)->allows(Permission::ModerateCommunity->value))->toBeTrue();

    roomAccessCannotEnter($reader, $room);
    roomAccessCannotEnter($moderator, $room);

    $this->activateModule('competition', $brand);

    expect(app(RoomAccess::class)->mayRead($reader, $room))->toBeTrue()
        ->and(app(RoomAccess::class)->mayWrite($reader, $room))->toBeTrue();
});

it('refuses everyone once the subject no longer exists', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $reader = User::factory()->create();
    $moderator = roomsGrant(User::factory()->create(), $brand->getKey(), Permission::ModerateCommunity->value);
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [], new ArrayObject([
        'read' => [$reader->id, $moderator->id],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom]);

    expect(Gate::forUser($moderator)->allows(Permission::ModerateCommunity->value))->toBeTrue();

    roomAccessCannotEnter($reader, $room);
    roomAccessCannotEnter($moderator, $room);
});

it('lets the subject\'s own staff read and moderate without community.moderate-community, and reports their role', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    $desk = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject([
        'moderate' => [$desk->id], 'roles' => [$desk->id => 'staff'],
    ])));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);

    $this->actingAs($desk);

    expect(app(RoomAccess::class)->mayRead($desk, $room))->toBeTrue()
        ->and(app(RoomAccess::class)->mayModerate($desk, $room))->toBeTrue()
        ->and(app(RoomAccess::class)->roleOf($desk, $room))->toBe('staff');
});

it('creates a room lazily with its subject\'s event, once, and refuses a subject described for another brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    $foreignId = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    roomsFreshRegistry(
        roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject, eventId: $eventId),
        roomsFakeSubjectType(RoomSubjectKind::Competition, 'competition', [$foreignId], new ArrayObject, brandId: (string) Str::ulid()),
    );
    $resolver = app(RoomResolver::class);

    $room = $resolver->ensure(RoomSubjectKind::MatchRoom, $matchId, $brand->getKey());

    expect($room)->toBeInstanceOf(Room::class)
        ->and($room->event_id)->toBe($eventId)
        ->and($room->brand_id)->toBe($brand->getKey())
        ->and($resolver->ensure(RoomSubjectKind::MatchRoom, $matchId, $brand->getKey())?->id)->toBe($room->id)
        ->and($resolver->ensure(RoomSubjectKind::MatchRoom, (string) Str::ulid(), $brand->getKey()))->toBeNull()
        ->and($resolver->ensure(RoomSubjectKind::Competition, $foreignId, $brand->getKey()))->toBeNull()
        ->and($resolver->typeFor($room)?->kind())->toBe(RoomSubjectKind::MatchRoom)
        ->and(Room::withoutBrandScope()->count())->toBe(1);
});

it('fills ShoutboxMessagePosted.eventId from the room\'s event for a match room', function (): void {
    $this->withBrand();
    Event::fake([ShoutboxMessagePosted::class]);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'event_id' => $eventId]);

    app(PostMessage::class)->handle($room, (string) Str::ulid(), new PostMessageData('GL HF'));

    Event::assertDispatched(ShoutboxMessagePosted::class, fn (ShoutboxMessagePosted $e): bool => $e->eventId === $eventId);
});

it('heals an event room an old pod created without its event_id: resolved, postable, filled', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Event::fake([ShoutboxMessagePosted::class]);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    Room::withoutBrandScope()->whereKey($room->id)->update(['event_id' => null]);

    $resolved = app(RoomResolver::class)->ensure(RoomSubjectKind::Event, $eventId, $brand->getKey());

    expect($resolved?->id)->toBe($room->id)
        ->and($resolved->event_id)->toBe($eventId)
        ->and(Room::withoutBrandScope()->find($room->id)?->event_id)->toBe($eventId);

    // A room read by another path (e.g. the channel) and still unhealed
    // posts too, and carries the event on the broadcast.
    $stale = Room::withoutBrandScope()->find($room->id);
    $stale->forceFill(['event_id' => null]);

    app(PostMessage::class)->handle($stale, (string) Str::ulid(), new PostMessageData('hello'));

    Event::assertDispatched(ShoutboxMessagePosted::class, fn (ShoutboxMessagePosted $e): bool => $e->eventId === $eventId);
});

it('resolves a subject\'s brand through brandOf() without describing it, and reads roles for several people at once (#428)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $subjectId = (string) Str::ulid();
    $rules = new ArrayObject;
    $type = roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$subjectId], $rules);
    $a = User::factory()->create();
    $b = User::factory()->create();
    $rules['roles'] = [(string) $a->getKey() => 'side_a'];

    expect($type->brandOf($subjectId))->toBe($brand->getKey())
        ->and($type->brandOf((string) Str::ulid()))->toBeNull()
        ->and($type->rolesOf([$a, $b], $subjectId))->toBe([(string) $a->getKey() => 'side_a']);
});
