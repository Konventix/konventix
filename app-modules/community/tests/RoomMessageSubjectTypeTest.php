<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Community\Interactions\RoomMessageSubjectType;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * Spec A7.3: one report subject for lines of every room kind, under the
 * stored `community/message` key; the queue names the room; system lines
 * are neither reportable nor removable.
 */
it('is registered under the stored community/message key', function (): void {
    expect(app(SubjectTypeRegistry::class)->find('community', 'message'))->toBeInstanceOf(RoomMessageSubjectType::class);
});

it('names the room and its event in the queue, and lets a reader of a match room report a line', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    $reader = User::factory()->create();
    $stranger = User::factory()->create();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject(['read' => [$reader->id]]), eventId: $eventId));

    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => $eventId]);
    $line = Message::factory()->for($room)->create(['body' => 'Der Server laggt']);
    $type = new RoomMessageSubjectType;

    $description = $type->describe($line->id);

    expect($description->label)->toBe('Fixture match · Der Server laggt')
        ->and($description->eventId)->toBe($eventId)
        ->and($description->removable)->toBeTrue();

    $this->actingAs($reader);
    expect($type->canView($reader, $line->id))->toBeTrue()
        ->and($type->canInteract($reader, $line->id))->toBeTrue();

    $this->actingAs($stranger);
    expect($type->canView($stranger, $line->id))->toBeFalse();
});

it('describes a line with no ambient brand, as the moderation queue does', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject, eventId: $eventId));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId, 'event_id' => $eventId]);
    $line = Message::factory()->for($room)->create(['body' => 'Der Server laggt']);

    app(BrandContext::class)->forget();

    $description = (new RoomMessageSubjectType)->describe($line->id);

    expect(app(BrandContext::class)->hasBrand())->toBeFalse()
        ->and($description->label)->toBe('Fixture match · Der Server laggt')
        ->and($description->eventId)->toBe($eventId);
});

it('labels a line with an empty excerpt by its room title alone, and a line without a room by its body', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $this->activateModule('competition', $brand);

    $matchId = (string) Str::ulid();
    roomsFreshRegistry(roomsFakeSubjectType(RoomSubjectKind::MatchRoom, 'competition', [$matchId], new ArrayObject));
    $room = Room::factory()->create(['subject_type' => RoomSubjectKind::MatchRoom, 'subject_id' => $matchId]);
    $empty = Message::factory()->for($room)->create(['body' => '   ']);
    $type = new RoomMessageSubjectType;

    expect($type->describe($empty->id)->label)->toBe('Fixture match');

    roomsFreshRegistry();

    $unregistered = Message::factory()->for($room)->create(['body' => 'Hallo']);

    expect($type->describe($unregistered->id)->label)->toBe('Hallo');
});

it('neither lets anybody report a system line nor offers to remove it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $system = Message::factory()->for($room)->system('recorded')->create();
    $member = shoutboxActivationAdmitted($brand->getKey(), $eventId);
    $type = new RoomMessageSubjectType;

    $this->actingAs($member);

    expect($type->canView($member, $system->id))->toBeTrue()
        ->and($type->canInteract($member, $system->id))->toBeFalse()
        ->and($type->describe($system->id)->removable)->toBeFalse()
        ->and(fn () => $type->removeSubject($system->id, 'Nein', (string) Str::ulid()))->toThrow(LogicException::class);
});
