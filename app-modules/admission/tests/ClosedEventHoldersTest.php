<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Actions\ClaimAdmission;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\EventClosing;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Models\Event as EventModel;
use Konventix\Identity\Models\User;
use Konventix\Registration\Models\Registration;

/**
 * Tickets of a closed event are locked for self-service (D-ADM-10, ADR-0092,
 * #621). An event is closed once Admission has heard `EventConcluded`,
 * `EventArchived` or `EventCancelled` (`admission_event_summaries.closed_at`);
 * the buyer and the claimant are then refused, the organiser at the desk still
 * corrects. The lifecycle decides — never the end date. Helper names prefixed
 * `closedEvent` (`.ai/rules/tests.md`).
 */

/** Closes an event the way Event does: by announcing the lifecycle change. */
function closedEventClose(string $brandId, string $eventId, string $how = 'concluded', string $at = '2026-10-20T22:00:00+00:00'): void
{
    event(match ($how) {
        'concluded' => new EventConcluded($eventId, $brandId, $at),
        'archived' => new EventArchived($eventId, $brandId, $at),
        'cancelled' => new EventCancelled($eventId, $brandId, 'weather', $at),
    });
}

/**
 * An event with a summary row, optionally closed, and a held or holder-less
 * ticket the buyer bought for it. The end date is long past in every case:
 * it must not matter.
 *
 * @return array{0: Admission, 1: string}
 */
function closedEventTicket(User $buyer, ?string $closedHow, bool $held = false): array
{
    $brand = test()->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId, ['starts_at' => '2020-01-01 10:00:00', 'ends_at' => '2020-01-02 18:00:00']);

    $admission = Admission::factory()->forRegistration((string) Str::ulid())->create([
        'event_id' => $eventId,
        'buyer_user_id' => $buyer->id,
        'holder_user_id' => $held ? (string) Str::ulid() : null,
        'state' => $held ? AdmissionState::Assigned : AdmissionState::Issued,
    ]);

    if ($closedHow !== null) {
        closedEventClose($brand->id, $eventId, $closedHow);
    }

    return [$admission, $eventId];
}

/** The ticket manager's props on the registration page, or null. */
function closedEventManager(AssertableInertia $page): ?array
{
    $slot = collect($page->toArray()['props']['slots'])->firstWhere('component', 'admission/TicketManagerSlot');

    return $slot === null ? null : $slot['props']['manager'];
}

// ---------------------------------------------------------------- projection

it('stamps closed_at when the event is concluded, archived or cancelled', function (string $how): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);

    expect(EventSummary::where('event_id', $eventId)->firstOrFail()->isClosed())->toBeFalse();

    closedEventClose($brand->id, $eventId, $how, '2026-10-20T22:30:00+02:00');

    $summary = EventSummary::where('event_id', $eventId)->firstOrFail();

    expect($summary->isClosed())->toBeTrue()
        // The instant, stored in UTC whatever offset the payload carried.
        ->and($summary->closed_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-20 20:30:00')
        ->and($summary->name)->toBe('Kon Fest 2026')
        ->and(EventClosing::isClosed($brand->id, $eventId))->toBeTrue();
})->with(['concluded', 'archived', 'cancelled']);

it('keeps the first closing: a later archive, a repeat or a replay do not move the stamp', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);

    closedEventClose($brand->id, $eventId, 'concluded', '2026-10-20T22:00:00+00:00');
    closedEventClose($brand->id, $eventId, 'archived', '2026-11-20T08:00:00+00:00');
    closedEventClose($brand->id, $eventId, 'concluded', '2026-12-01T08:00:00+00:00');

    expect(EventSummary::where('event_id', $eventId)->count())->toBe(1)
        ->and(EventSummary::where('event_id', $eventId)->firstOrFail()->closed_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-20 22:00:00');

    // The first one it was *given* wins, not the earliest instant: an event
    // heard as archived first and replayed as concluded keeps the archive.
    $other = (string) Str::ulid();
    ticketEventSummary($brand, $other);
    closedEventClose($brand->id, $other, 'archived', '2026-11-20T08:00:00+00:00');
    closedEventClose($brand->id, $other, 'concluded', '2026-10-20T22:00:00+00:00');

    expect(EventSummary::where('event_id', $other)->firstOrFail()->closed_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-11-20 08:00:00');
});

it('creates the row when the event was never heard, and later details do not erase the closing', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    closedEventClose($brand->id, $eventId, 'archived');

    $summary = EventSummary::where('event_id', $eventId)->firstOrFail();

    expect($summary->brand_id)->toBe($brand->id)
        ->and($summary->name)->toBeNull()
        ->and($summary->isClosed())->toBeTrue();

    event(new EventDetailsUpdated(eventId: $eventId, brandId: $brand->id, slug: 'late', name: 'Late Name'));
    event(new EventCreated(eventId: $eventId, brandId: $brand->id, slug: 'late', name: 'Late Name', startsAt: '2020-01-01 10:00:00', endsAt: '2020-01-02 18:00:00', timezone: 'Europe/Berlin', predecessorEventId: null));

    $summary = EventSummary::where('event_id', $eventId)->firstOrFail();

    expect(EventSummary::where('event_id', $eventId)->count())->toBe(1)
        ->and($summary->name)->toBe('Late Name')
        ->and($summary->isClosed())->toBeTrue();
});

it('closes only the event it names, in its own brand', function (): void {
    $brand = $this->withBrand();
    $closed = (string) Str::ulid();
    $open = (string) Str::ulid();
    ticketEventSummary($brand, $closed);
    ticketEventSummary($brand, $open);

    closedEventClose($brand->id, $closed);

    expect(EventClosing::isClosed($brand->id, $closed))->toBeTrue()
        ->and(EventClosing::isClosed($brand->id, $open))->toBeFalse()
        ->and(EventClosing::isClosed((string) Str::ulid(), $closed))->toBeFalse()
        // No summary at all: open, the guard fails open.
        ->and(EventClosing::isClosed($brand->id, (string) Str::ulid()))->toBeFalse();
});

it('is backfilled by event:replay-details --with-state, archived alone included', function (): void {
    $this->withBrand();
    $concluded = EventModel::factory()->concluded()->create(['concluded_at' => '2026-06-17 22:00:00']);
    $archived = EventModel::factory()->archived()->create(['concluded_at' => null, 'archived_at' => '2026-07-01 08:00:00']);
    $cancelled = EventModel::factory()->cancelled()->create(['cancelled_at' => '2026-05-01 09:00:00']);
    $published = EventModel::factory()->published()->create();
    $ids = [$concluded->id, $archived->id, $cancelled->id, $published->id];

    // Without the flag the replay names and schedules a row and says nothing
    // of the lifecycle: the summaries exist, none is closed.
    foreach ($ids as $id) {
        $this->artisan('event:replay-details', ['--event' => $id])->assertSuccessful();
    }

    expect(EventSummary::query()->whereIn('event_id', $ids)->count())->toBe(4)
        ->and(EventSummary::query()->whereIn('event_id', $ids)->whereNotNull('closed_at')->count())->toBe(0);

    foreach ($ids as $id) {
        $this->artisan('event:replay-details', ['--event' => $id, '--with-state' => true])->assertSuccessful();
    }

    $closedAt = fn (string $id): ?string => EventSummary::where('event_id', $id)->firstOrFail()->closed_at?->utc()->format('Y-m-d H:i:s');

    expect($closedAt($concluded->id))->toBe('2026-06-17 22:00:00')
        ->and($closedAt($archived->id))->toBe('2026-07-01 08:00:00')
        ->and($closedAt($cancelled->id))->toBe('2026-05-01 09:00:00')
        // A past-or-not event that is only published stays open: the
        // lifecycle decides, not the clock (D-ADM-10).
        ->and($closedAt($published->id))->toBeNull();

    expect($published->fresh()->state)->toBe(EventLifecycleState::Published);

    // A second replay changes nothing.
    $this->artisan('event:replay-details', ['--event' => $archived->id, '--with-state' => true])->assertSuccessful();

    expect($closedAt($archived->id))->toBe('2026-07-01 08:00:00');
});

// ------------------------------------------------------------------- Actions

it('refuses the buyer to name themselves the holder of a ticket of a closed event', function (string $how): void {
    $buyer = User::factory()->create();
    [$admission] = closedEventTicket($buyer, $how);

    expect(fn () => app(AssignHolder::class)->handle($admission, $buyer->id, AssignHolder::ACTOR_MANAGER, $buyer->id))
        ->toThrow(EventClosedException::class, 'This event is over, so its tickets can no longer change hands.');

    expect($admission->fresh()->holder_user_id)->toBeNull()
        ->and($admission->fresh()->state)->toBe(AdmissionState::Issued);
})->with(['concluded', 'archived', 'cancelled']);

it('refuses the buyer to take a ticket of a closed event back', function (string $how): void {
    $buyer = User::factory()->create();
    [$admission] = closedEventTicket($buyer, $how, held: true);
    $holder = $admission->holder_user_id;

    expect(fn () => app(UnassignHolder::class)->handle($admission, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER))
        ->toThrow(EventClosedException::class);

    expect($admission->fresh()->holder_user_id)->toBe($holder)
        ->and($admission->fresh()->state)->toBe(AdmissionState::Assigned);
})->with(['concluded', 'archived', 'cancelled']);

it('refuses the buyer an invitation to a ticket of a closed event, and the link it never gets', function (string $how): void {
    $buyer = User::factory()->create();
    [$admission] = closedEventTicket($buyer, $how);

    expect(fn () => app(IssueAdmissionClaimLink::class)->handle($admission, 'friend@example.test'))
        ->toThrow(EventClosedException::class);

    expect(AdmissionClaimLink::withoutBrandScope()->where('admission_id', $admission->id)->count())->toBe(0);
})->with(['concluded', 'archived', 'cancelled']);

it('refuses a claim of a link minted before the event closed', function (string $how): void {
    $buyer = User::factory()->create();
    [$admission, $eventId] = closedEventTicket($buyer, null);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission);
    closedEventClose($admission->brand_id, $eventId, $how);
    $claimant = User::factory()->create();

    expect(fn () => app(ClaimAdmission::class)->handle($link->id, $claimant->id))
        ->toThrow(EventClosedException::class);

    expect($admission->fresh()->holder_user_id)->toBeNull()
        ->and($link->fresh()->claimed_at)->toBeNull();
})->with(['concluded', 'archived', 'cancelled']);

it('lets the organiser at the desk still change a holder on a closed event, with the permission', function (): void {
    $buyer = User::factory()->create();
    [$admission] = closedEventTicket($buyer, 'concluded');
    $brandId = $admission->brand_id;
    $someone = (string) Str::ulid();

    $assigner = admissionUserWithPermission($brandId, 'admission.assign-holder');
    $named = app(AssignHolder::class)->handle($admission, $someone, AssignHolder::ACTOR_OPERATOR, $assigner->id);

    expect($named->holder_user_id)->toBe($someone)
        ->and($named->state)->toBe(AdmissionState::Assigned);

    $reassigner = admissionUserWithPermission($brandId, 'admission.reassign-holder');
    $taken = app(UnassignHolder::class)->handle($named, UnassignHolder::ACTOR_OPERATOR, $reassigner->id, UnassignHolder::REASON_DESK);

    expect($taken->holder_user_id)->toBeNull();

    // Without the permission the desk is still refused — by the desk's own rule.
    $nobody = User::factory()->create();

    expect(fn () => app(AssignHolder::class)->handle($admission, $someone, AssignHolder::ACTOR_OPERATOR, $nobody->id))
        ->toThrow(AuthorizationException::class);
});

it('does not read the clock: an open event whose end is long past still lets the buyer change holders', function (): void {
    $buyer = User::factory()->create();
    [$admission, $eventId] = closedEventTicket($buyer, null);

    // The summary ended in January 2020 (`closedEventTicket()`), and nothing
    // has concluded the event: it is a past event that is still `published`.
    expect(EventSummary::where('event_id', $eventId)->firstOrFail()->ends_at->year)->toBe(2020);

    $named = app(AssignHolder::class)->handle($admission, $buyer->id, AssignHolder::ACTOR_MANAGER, $buyer->id);
    $taken = app(UnassignHolder::class)->handle($named, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER);
    $link = app(IssueAdmissionClaimLink::class)->handle($taken, 'friend@example.test');
    $claimant = User::factory()->create();

    expect(app(ClaimAdmission::class)->handle($link->id, $claimant->id, 'friend@example.test')->holder_user_id)->toBe($claimant->id);
});

// ------------------------------------------------------------------ Routes

it('answers a closed event\'s holder routes with the form error and changes nothing', function (): void {
    $buyer = User::factory()->create();
    [$free] = closedEventTicket($buyer, 'concluded');
    [$held] = closedEventTicket($buyer, 'archived', held: true);
    $message = 'This event is over, so its tickets can no longer change hands.';

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$free->registration_id)
        ->post('/my/admissions/'.$free->id.'/holder')
        ->assertRedirect()
        ->assertSessionHasErrors(['holder' => $message]);

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$held->registration_id)
        ->delete('/my/admissions/'.$held->id.'/holder')
        ->assertRedirect()
        ->assertSessionHasErrors(['holder' => $message]);

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$free->registration_id)
        ->post('/my/admissions/'.$free->id.'/invite', ['email' => 'friend@example.test'])
        ->assertRedirect()
        ->assertSessionHasErrors(['email' => $message]);

    expect($free->fresh()->holder_user_id)->toBeNull()
        ->and($held->fresh()->holder_user_id)->not->toBeNull()
        ->and(AdmissionClaimLink::withoutBrandScope()->where('admission_id', $free->id)->count())->toBe(0);
});

it('lets the buyer still withdraw an invitation after the event closed', function (): void {
    $buyer = User::factory()->create();
    [$admission, $eventId] = closedEventTicket($buyer, null);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission, 'friend@example.test');
    closedEventClose($admission->brand_id, $eventId);

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$admission->registration_id)
        ->delete('/my/admissions/'.$admission->id.'/invite')
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($link->fresh()->revoked_at)->not->toBeNull();
});

it('answers a claim link opened after the event closed with the 410 of an expired one', function (): void {
    $buyer = User::factory()->create();
    [$admission, $eventId] = closedEventTicket($buyer, null);
    $link = app(IssueAdmissionClaimLink::class)->handle($admission);
    $url = app(ClaimLinkUrl::class)->urlFor($link);
    $claimant = User::factory()->create();

    // Open: the landing page renders.
    $this->actingAs($claimant)->get($url)->assertOk();

    closedEventClose($admission->brand_id, $eventId, 'archived');

    $this->actingAs($claimant)->get($url)->assertStatus(410);
    $this->actingAs($claimant)->post($url)->assertStatus(410);

    expect($admission->fresh()->holder_user_id)->toBeNull()
        ->and($link->fresh()->claimed_at)->toBeNull();
});

// ------------------------------------------------------------ Ticket manager

it('tells the ticket manager that the event is over, and not before', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $registration = Registration::factory()->create(['registrant_user_id' => $user->getKey()]);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    Admission::factory()->create([
        'registration_id' => $registration->getKey(),
        'event_id' => $eventId,
        'buyer_user_id' => $user->getKey(),
        'holder_user_id' => null,
    ]);

    $this->actingAs($user)
        ->get('/my/registrations/'.$registration->getKey())
        ->assertInertia(fn (AssertableInertia $page) => expect(closedEventManager($page)['eventClosed'])->toBeFalse());

    closedEventClose($brand->id, $eventId, 'cancelled');

    $this->actingAs($user)
        ->get('/my/registrations/'.$registration->getKey())
        ->assertInertia(function (AssertableInertia $page): void {
            $manager = closedEventManager($page);

            expect($manager['eventClosed'])->toBeTrue()
                ->and($manager['ticketCount'])->toBe(1)
                ->and($manager['admissions'][0]['holderUserId'])->toBeNull();
        });
});
