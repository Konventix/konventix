<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Gdpr\IdentityGdprHandler;
use Konventix\Identity\Models\User;

/**
 * ADR-0089 §1: the opt-in to be named — by handle — on an event's public seat
 * plan is a choice of its own on the profile-of-record: default off, separate
 * from `profile_visibility` and from `listed_in_attendees`, carried on
 * `UserProfileUpdated` so Resources' seat read model can learn it without
 * reading `users`.
 */
it('defaults a fresh user to not shown on the seat plan', function (): void {
    $user = User::factory()->create();

    expect($user->show_seat_publicly)->toBeFalse();
});

it('persists the checkbox from the settings form and carries it on the event', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    Event::fake([UserProfileUpdated::class]);

    // A checked HTML checkbox arrives as the string "1", not a boolean.
    $this->actingAs($user)
        ->patch('/settings/profile', [
            'name' => $user->name, 'email' => $user->email,
            'username' => $user->username,
            'visibility' => 'internal',
            'showSeatPublicly' => '1',
        ])
        ->assertRedirect();

    expect($user->refresh()->show_seat_publicly)->toBeTrue()
        // The attendee list is a choice of its own: ticking one does not tick the other.
        ->and($user->listed_in_attendees)->toBeFalse();

    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->userId === $user->id
        && $event->showSeatPublicly === true
        && $event->listedInAttendees === false);
});

it('keeps the two disclosures apart in both directions', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['listed_in_attendees' => true]);

    Event::fake([UserProfileUpdated::class]);

    $this->actingAs($user)
        ->patch('/settings/profile', [
            'name' => $user->name, 'email' => $user->email,
            'username' => $user->username,
            'visibility' => 'internal',
            'listedInAttendees' => '1',
        ])
        ->assertRedirect();

    expect($user->refresh()->listed_in_attendees)->toBeTrue()
        ->and($user->show_seat_publicly)->toBeFalse();
});

it('reads an absent checkbox as opting out again', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['show_seat_publicly' => true]);

    Event::fake([UserProfileUpdated::class]);

    $this->actingAs($user)
        ->patch('/settings/profile', [
            'name' => $user->name, 'email' => $user->email,
            'username' => $user->username,
            'visibility' => 'internal',
        ])
        ->assertRedirect();

    expect($user->refresh()->show_seat_publicly)->toBeFalse();

    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->userId === $user->id
        && $event->showSeatPublicly === false);
});

it('rejects a value that is not a boolean', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from('/settings/profile')
        ->patch('/settings/profile', [
            'name' => $user->name, 'email' => $user->email,
            'username' => $user->username,
            'visibility' => 'internal',
            'showSeatPublicly' => 'perhaps',
        ])
        ->assertSessionHasErrors('showSeatPublicly');

    expect($user->refresh()->show_seat_publicly)->toBeFalse();
});

it('shows the current choice on the settings page', function (): void {
    $this->withBrand();
    $user = User::factory()->create(['show_seat_publicly' => true]);

    $this->actingAs($user)
        ->get('/settings/profile')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('profile.showSeatPublicly', true)
            ->where('profile.listedInAttendees', false));
});

it('exports the choice with the account and resets it on anonymization', function (): void {
    $user = User::factory()->create(['show_seat_publicly' => true]);

    $export = app(IdentityGdprHandler::class)->exportFor(SubjectRef::forUser($user->getKey()));

    expect($export['account']['show_seat_publicly'])->toBeTrue();

    app(IdentityGdprHandler::class)->delete(SubjectRef::forUser($user->getKey()), DeletionMode::Anonymize);

    expect($user->refresh()->show_seat_publicly)->toBeFalse();
});

it('replays the choice so the seat read model can learn it', function (): void {
    $shown = User::factory()->create(['show_seat_publicly' => true]);
    $quiet = User::factory()->create();

    Event::fake([UserProfileUpdated::class]);

    $this->artisan('identity:replay-profiles')->assertSuccessful();

    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->userId === $shown->getKey()
        && $event->showSeatPublicly === true);
    Event::assertDispatched(UserProfileUpdated::class, fn (UserProfileUpdated $event): bool => $event->userId === $quiet->getKey()
        && $event->showSeatPublicly === false);
});

it('has every place that announces a profile say what the person chose about the seat plan', function (): void {
    // The event's parameter defaults to "no" for a hand-built payload; a
    // dispatch site that forgot it would withhold the consent for good. Every
    // place that builds the event in this module names it.
    $sites = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src')) as $file) {
        if ($file->getExtension() !== 'php' || $file->getFilename() === 'UserProfileUpdated.php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        if (str_contains($source, 'new UserProfileUpdated(')) {
            $sites[$file->getFilename()] = substr_count($source, 'new UserProfileUpdated(') === substr_count($source, 'showSeatPublicly: $user->show_seat_publicly');
        }
    }

    expect($sites)->not->toBeEmpty()
        ->and(array_filter($sites, fn (bool $ok): bool => ! $ok))->toBe([]);
});
