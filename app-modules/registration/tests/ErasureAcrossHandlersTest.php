<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Jobs\RunSubjectDeletion;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Event\Models\Event;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Registration\Attendees\PublicAttendees;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * #697: after every GDPR handler had run on an account, the registrant read
 * model still held the real name, address and handle, and `listed` kept the
 * name on the public attendee list — Identity's erasure announces
 * `UserAnonymized` only and nothing here listened. Exercised through the
 * whole registry, as `RunSubjectDeletion` does, in both orders.
 *
 * Helpers prefixed `erasureCase*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/** @return array{0: User, 1: Event, 2: Registration} */
function erasureCaseHolder(): array
{
    $user = User::factory()->create([
        'name' => 'Erika Realname',
        'email' => 'erika.real@example.test',
        'username' => 'erika-real',
        'listed_in_attendees' => true,
    ]);

    $event = Event::factory()->published()->create();
    EventSummary::query()->create([
        'event_id' => $event->getKey(),
        'name' => $event->name,
        'slug' => $event->slug,
        'visibility' => EventSummary::VISIBILITY_PUBLIC,
        'public_since' => Carbon::now()->subWeek(),
        'attendee_list_visibility' => 'public',
    ]);

    // The real projection hears the real account event.
    event(new UserProfileUpdated(
        userId: (string) $user->getKey(),
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: true,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    $type = RegistrationType::factory()->forEvent($event->getKey())->create();
    $registration = Registration::factory()->forType($type)->forRegistrant((string) $user->getKey())->confirmed()->create();
    registrationHeldTicket($registration);

    return [$user, $event, $registration];
}

function erasureCaseRun(User $user, DeletionMode $mode, bool $reversed): void
{
    $request = DataSubjectRequest::create([
        'subject_id' => $user->getKey(),
        'type' => DataSubjectRequestType::Deletion,
        'mode' => $mode,
        'deadline_at' => now()->addDays(30),
    ]);

    if (! $reversed) {
        (new RunSubjectDeletion($request->getKey()))
            ->handle(app(GdprHandlerRegistry::class), app(ActionDispatcher::class));

        return;
    }

    // The order of handlers must not matter: Registration's before Identity's.
    $subject = $request->subject();
    $handlers = app(GdprHandlerRegistry::class)->all()->reverse();

    foreach ($handlers as $handler) {
        $handler->delete($subject, $mode);
    }
}

it('leaves no name, address or handle of an erased account in the registrant row, the public list or the export', function (DeletionMode $mode, bool $reversed): void {
    $brand = $this->withBrand();
    [$user, $event] = erasureCaseHolder();
    [, $admin] = registrationTypeOperator(['platform.access-admin', 'registration.export-registrations']);

    expect(PublicAttendees::named($event->getKey())->pluck('username')->all())->toBe(['erika-real']);

    erasureCaseRun($user, $mode, $reversed);

    $row = Registrant::query()->findOrFail((string) $user->getKey());

    expect($row->display_name)->toBe('Deleted account')
        ->and($row->email)->toBe('anonymized-'.$user->getKey().'@invalid')
        ->and($row->username)->toBe('deleted-'.strtolower((string) $user->getKey()))
        ->and($row->listed)->toBeFalse()
        ->and(PublicAttendees::named($event->getKey())->count())->toBe(0);

    $csv = $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registrations/export')
        ->assertOk()
        ->streamedContent();

    expect($csv)->not->toContain('Erika')
        ->and($csv)->not->toContain('erika.real@example.test')
        ->and($csv)->toContain('Deleted account');

    // A later replay of Identity's profiles projects the same tombstone.
    $this->artisan('identity:replay-profiles')->assertSuccessful();

    $replayed = Registrant::query()->findOrFail((string) $user->getKey());

    expect($replayed->only(['display_name', 'email', 'username', 'listed']))
        ->toBe($row->only(['display_name', 'email', 'username', 'listed']));
})->with([
    'anonymize, registry order' => [DeletionMode::Anonymize, false],
    'erase, registry order' => [DeletionMode::Erase, false],
    'anonymize, reversed order' => [DeletionMode::Anonymize, true],
    'erase, reversed order' => [DeletionMode::Erase, true],
]);
