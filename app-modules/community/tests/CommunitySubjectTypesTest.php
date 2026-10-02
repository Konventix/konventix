<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Identity\Models\User;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('lets members read and write a profile wall and keeps it from guests and non-members', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $owner = communityWallMakeAccount((string) $brand->getKey(), 'wallowner', 'public');
    $member = communityWallMakeAccount((string) $brand->getKey(), 'wallreader');
    $outsider = User::factory()->create();

    $subjects = app(Subjects::class);
    $subject = $subjects->resolve('community', 'profile', (string) $owner->getKey(), $member);

    expect($subject->commentMode())->toBe(CommentMode::Open)
        ->and($subject->allows(InteractionKind::React))->toBeFalse()
        ->and($subject->ownerId())->toBe((string) $owner->getKey())
        ->and($subject->describe()->url)->toBe('/u/'.$owner->username)
        ->and($subject->describe()->removable)->toBeFalse()
        ->and(fn () => $subjects->resolve('community', 'profile', (string) $owner->getKey(), null))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $subjects->resolve('community', 'profile', (string) $owner->getKey(), $outsider))->toThrow(NotFoundHttpException::class);
});

it('lets a room participant report a message, only report it, and removes it as a tombstone', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('community', $brand);
    $eventId = (string) Str::ulid();
    $participant = shoutboxActivationAdmitted((string) $brand->getKey(), $eventId);
    $room = Room::factory()->create(['subject_id' => $eventId]);
    $message = Message::factory()->for($room)->create();

    $this->actingAs($participant);
    $subject = app(Subjects::class)->resolve('community', 'message', $message->id, $participant);

    expect($subject->allows(InteractionKind::Report))->toBeTrue()
        ->and($subject->allows(InteractionKind::Comment))->toBeFalse()
        ->and($subject->commentMode())->toBe(CommentMode::Off)
        ->and($subject->describe()->eventId)->toBe($eventId);

    app(SubjectTypeRegistry::class)->find('community', 'message')->removeSubject($message->id, 'Abuse', (string) User::factory()->create()->getKey());

    expect($message->refresh()->deleted_at)->not->toBeNull()
        ->and($message->deleted_reason)->toBe('Abuse');
});
