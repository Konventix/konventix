<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Community\Actions\EnterRoom;
use Konventix\Community\Actions\LeaveRoom;
use Konventix\Community\Actions\LockRoom;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Actions\UnlockRoom;
use Konventix\Community\Actions\UnmuteParticipant;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Enums\ConnectionStatus;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Queries\ModerationRoomQuery;
use Konventix\Community\Queries\ProfileQuery;
use Konventix\Community\Queries\RoomMessagesQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Events\ActionAuthorizationDenied;

/**
 * Spec D1/D2: a denial per Community Action, audited as
 * `authorization.denied`, with nothing written. The behaviour of an allowed
 * call is the regression net's (`Shoutbox*Test.php`).
 */
function shoutboxAuthDispatcher(User $user): ActionDispatcher
{
    return app(ActionDispatcher::class)->as(Actor::fromPrincipal($user));
}

it('denies a post to a member the room would not admit, audits it, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Event::fake([ActionAuthorizationDenied::class]);

    $room = Room::factory()->create();
    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => shoutboxAuthDispatcher($stranger)->dispatch(PostMessage::class, $room, $stranger->id, new PostMessageData('Hallo')))
        ->toThrow(AuthorizationDenied::class);

    Event::assertDispatched(ActionAuthorizationDenied::class, fn (ActionAuthorizationDenied $e): bool => $e->actionClass === PostMessage::class
        && $e->actorId === $stranger->id);
    expect(Message::withoutBrandScope()->count())->toBe(0);
});

it('denies an admitted member posting in somebody else\'s name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $this->actingAs($member);

    expect(fn () => shoutboxAuthDispatcher($member)->dispatch(PostMessage::class, $room, (string) Str::ulid(), new PostMessageData('Hallo')))
        ->toThrow(AuthorizationDenied::class);

    // ...and lets them post in their own.
    $line = shoutboxAuthDispatcher($member)->dispatch(PostMessage::class, $room, $member->id, new PostMessageData('Hallo'));

    expect($line)->toBeInstanceOf(Message::class)
        ->and($line->author_user_id)->toBe($member->id);
});

dataset('moderator actions', [
    'lock' => [LockRoom::class, fn (Room $room, Message $line, string $by): array => [$room, $by, 'Zu laut']],
    'unlock' => [UnlockRoom::class, fn (Room $room, Message $line, string $by): array => [$room]],
    'mute' => [MuteParticipant::class, fn (Room $room, Message $line, string $by): array => [$room, (string) $line->author_user_id, $by, 'Spam', 10]],
    'unmute' => [UnmuteParticipant::class, fn (Room $room, Message $line, string $by): array => [$room, (string) $line->author_user_id]],
    'remove' => [RemoveMessage::class, fn (Room $room, Message $line, string $by): array => [$line, $by, 'Spam']],
]);

it('denies a moderator action to an admitted participant without ModerateCommunity, audited', function (string $action, Closure $arguments): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    Event::fake([ActionAuthorizationDenied::class]);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $line = Message::factory()->for($room)->create();
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $this->actingAs($member);

    expect(fn () => shoutboxAuthDispatcher($member)->dispatch($action, ...$arguments($room, $line, $member->id)))
        ->toThrow(AuthorizationDenied::class);

    Event::assertDispatched(ActionAuthorizationDenied::class, fn (ActionAuthorizationDenied $e): bool => $e->actionClass === $action);
    expect($room->refresh()->locked_at)->toBeNull()
        ->and($line->refresh()->isRemoved())->toBeFalse();
})->with('moderator actions');

it('lets a named system actor remove a line, as the moderation queue does', function (): void {
    $this->withBrand();

    $line = Message::factory()->create();

    app(ActionDispatcher::class)->as(Actor::system('community:moderation-queue'))
        ->dispatch(RemoveMessage::class, $line, (string) Str::ulid(), 'Spam');

    expect($line->refresh()->isRemoved())->toBeTrue();
});

it('denies a heartbeat for a room the member may not read, and leaving somebody else\'s entry', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $room = Room::factory()->create();
    $stranger = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => shoutboxAuthDispatcher($stranger)->dispatch(EnterRoom::class, $room, $stranger, ConnectionStatus::Online))
        ->toThrow(AuthorizationDenied::class)
        ->and(fn () => shoutboxAuthDispatcher($stranger)->dispatch(LeaveRoom::class, $room, $other))
        ->toThrow(AuthorizationDenied::class);
});

it('reads a room\'s lines through the Query for an admitted member and refuses a stranger', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $line = Message::factory()->for($room)->create();
    Message::factory()->create();

    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $this->actingAs($member);

    expect(shoutboxAuthDispatcher($member)->query(RoomMessagesQuery::class, $room)->pluck('id')->all())->toBe([$line->id]);

    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => shoutboxAuthDispatcher($stranger)->query(RoomMessagesQuery::class, $room))
        ->toThrow(AuthorizationDenied::class);
});

it('refuses the moderation desk read without ModerateCommunity', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    expect(fn () => shoutboxAuthDispatcher($user)->query(ModerationRoomQuery::class, (string) Str::ulid()))
        ->toThrow(AuthorizationDenied::class);
});

it('reads a profile page through the Query: a guest as the public system actor, a member as themselves', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $public = communityWallMakeAccount($brand->getKey(), 'grace-hopper', 'public');
    $internal = communityWallMakeAccount($brand->getKey(), 'ada-lovelace');
    $guest = app(ActionDispatcher::class)->as(Actor::system('community:public'));

    expect($guest->query(ProfileQuery::class, 'grace-hopper')->sole()->getKey())->toBe($public->id)
        ->and(fn () => $guest->query(ProfileQuery::class, 'ada-lovelace'))->toThrow(AuthorizationDenied::class);

    $this->actingAs($public);

    expect(shoutboxAuthDispatcher($public)->query(ProfileQuery::class, 'ada-lovelace')->sole()->member?->user_id)->toBe($internal->id);
});
