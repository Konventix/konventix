<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Gdpr\AdmissionGdprHandler;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\Person;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * The holder's badge label settings (#655, D-BDG-03, D-BDG-09): defaults,
 * saving, the preview that is the print, the holder-only rule, crew and the
 * reset when the holder changes.
 */
function badgeScene(Brand $brand, array $admission = []): array
{
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $holder = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $holder->id], [
        'display_name' => 'Erika Musterfrau', 'username' => 'erika', 'email' => $holder->email,
        'social_links' => ['discord' => 'erika#1'],
    ]);
    $row = Admission::factory()->create(array_merge([
        'event_id' => $eventId, 'holder_user_id' => $holder->id, 'state' => AdmissionState::Assigned, 'role' => 'visitor',
    ], $admission));

    return [$holder, $row];
}

it('defaults to username, seat and ticket type, without name and handles', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());

    $selection = app(BadgeFieldsResolver::class)->selectionFor($admission);
    $fields = app(BadgeFieldsResolver::class)->resolve($admission);

    expect($selection->toArray())->toBe(['username' => true, 'name' => false, 'seat' => true, 'ticket_type' => true, 'social_handles' => false])
        ->and($fields->username)->toBe('erika')
        ->and($fields->name)->toBeNull()
        ->and($fields->socialHandles)->toBe([])
        ->and($fields->ticketType)->toBe('visitor');

    $this->actingAs($holder)->get('/my/tickets/'.$admission->id)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('badge.username', true)
        ->where('badge.name', false)
        ->where('badge.hasUsername', true)
        ->where('badge.ticketTypeLocked', false));
});

it('saves the holder\'s choice and the label follows it', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());

    $this->actingAs($holder)->put('/my/tickets/'.$admission->id.'/badge', [
        'username' => false, 'name' => true, 'seat' => false, 'ticket_type' => false, 'social_handles' => true,
    ])->assertSessionHasNoErrors();

    $fields = app(BadgeFieldsResolver::class)->resolve($admission->fresh());

    expect($fields->username)->toBeNull()
        ->and($fields->name)->toBe('Erika Musterfrau')
        ->and($fields->ticketType)->toBeNull()
        ->and($fields->socialHandles)->toBe([['network' => 'discord', 'handle' => 'erika#1']]);

    $this->actingAs($holder)->put('/my/tickets/'.$admission->id.'/badge', ['username' => true])->assertSessionHasErrors();
});

it('lets only the holder change or preview, not the buyer or a stranger', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());
    $buyer = User::factory()->create();
    $admission->forceFill(['buyer_user_id' => $buyer->id])->save();
    $payload = ['username' => true, 'name' => true, 'seat' => true, 'ticket_type' => true, 'social_handles' => true];

    $this->actingAs($buyer)->put('/my/tickets/'.$admission->id.'/badge', $payload)->assertNotFound();
    $this->actingAs($buyer)->get('/my/tickets/'.$admission->id.'/badge-label.png')->assertNotFound();
    $this->actingAs(User::factory()->create())->put('/my/tickets/'.$admission->id.'/badge', $payload)->assertNotFound();
    $this->actingAs($buyer)->get('/my/tickets/'.$admission->id)->assertInertia(fn (AssertableInertia $page) => $page->where('badge', null));

    expect(BadgeSetting::withoutBrandScope()->count())->toBe(0);
});

it('serves the preview as the same 1-bit png, honouring unsaved switches', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());

    $saved = $this->actingAs($holder)->get('/my/tickets/'.$admission->id.'/badge-label.png')->assertOk()->assertHeader('Content-Type', 'image/png');
    $png = $saved->getContent();

    expect(array_slice(getimagesizefromstring($png), 0, 2))->toBe([1109, 608])
        ->and(ord($png[24]))->toBe(1);

    $off = $this->actingAs($holder)->get('/my/tickets/'.$admission->id.'/badge-label.png?username=0&name=0&seat=0&ticket_type=0&social_handles=0')->getContent();

    // Everything off leaves only the QR, so the image differs from the default.
    expect($off)->not->toBe($png);
});

it('forces the ticket type on for a crew admission', function (): void {
    [$holder, $crew] = badgeScene($this->withBrand(), ['registration_id' => null, 'role' => 'orga_team']);

    $this->actingAs($holder)->put('/my/tickets/'.$crew->id.'/badge', [
        'username' => true, 'name' => false, 'seat' => true, 'ticket_type' => false, 'social_handles' => false,
    ])->assertSessionHasNoErrors();

    $fields = app(BadgeFieldsResolver::class)->resolve($crew->fresh());
    expect($fields->ticketType)->toBe('orga team');

    $this->actingAs($holder)->get('/my/tickets/'.$crew->id)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('badge.ticketTypeLocked', true)->where('badge.ticketType', true));
});

it('resets the settings when the holder changes', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());
    $this->actingAs($holder)->put('/my/tickets/'.$admission->id.'/badge', [
        'username' => false, 'name' => true, 'seat' => false, 'ticket_type' => false, 'social_handles' => true,
    ]);

    $next = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $next->id], ['display_name' => 'Next', 'username' => 'next', 'email' => $next->email]);
    $admission->forceFill(['holder_user_id' => $next->id])->save();

    expect(app(BadgeFieldsResolver::class)->selectionFor($admission->fresh())->toArray())
        ->toBe(['username' => true, 'name' => false, 'seat' => true, 'ticket_type' => true, 'social_handles' => false]);
});

it('has no QR without a username', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());
    Person::query()->whereKey($holder->id)->update(['username' => null]);

    $fields = app(BadgeFieldsResolver::class)->resolve($admission);

    expect($fields->qrUrl)->toBeNull()->and($fields->username)->toBeNull();
    $this->actingAs($holder)->get('/my/tickets/'.$admission->id)->assertInertia(fn (AssertableInertia $page) => $page->where('badge.hasUsername', false));
});

it('projects social handles from the profile event', function (): void {
    [$holder] = badgeScene($this->withBrand());

    event(new UserProfileUpdated(
        userId: $holder->id, email: $holder->email, displayName: 'Erika', username: 'erika', tagline: null, statusEmoji: null,
        socialLinks: ['steam' => 'erikasteam'], visibility: 'public', listedInAttendees: false, locale: 'de', updatedAt: now()->toIso8601String(),
    ));

    expect(Person::query()->find($holder->id)->social_links)->toBe(['steam' => 'erikasteam']);
});

it('exports and deletes the holder\'s badge settings', function (): void {
    [$holder, $admission] = badgeScene($this->withBrand());
    $this->actingAs($holder)->put('/my/tickets/'.$admission->id.'/badge', [
        'username' => true, 'name' => true, 'seat' => true, 'ticket_type' => true, 'social_handles' => false,
    ]);

    $export = (new AdmissionGdprHandler)->exportFor(SubjectRef::forUser($holder->id));
    expect($export['badge_settings'])->toHaveCount(1)
        ->and($export['badge_settings'][0]['admission_id'])->toBe($admission->id)
        ->and($export['badge_settings'][0]['fields']['name'])->toBeTrue();

    (new AdmissionGdprHandler)->delete(SubjectRef::forUser($holder->id), DeletionMode::Anonymize);

    expect(BadgeSetting::withoutBrandScope()->count())->toBe(0);
});
