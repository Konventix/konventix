<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Actions\RevokeAdmissionsForRegistration;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Models\Event;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Attendees\PublicAttendees;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\HeldTicket;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * "Who is coming" counts and names ticket holders, not buyers (#682, ADR-0064
 * amendment). The unit is the live ticket of a confirmed registration: each
 * person holding one counts once, each ticket nobody holds yet counts once,
 * and a name needs the holder's own opt-in. Tickets arrive through
 * Admission's events into `registration_held_tickets`, so every arrangement
 * below goes through the real listener.
 *
 * Helpers prefixed `holdersCase*` — Pest helpers are process-global
 * (.ai/rules/tests.md). The ticket helpers live in this module's Helpers.php.
 */
function holdersCaseEvent(string $attendeeList = 'public'): array
{
    $event = Event::factory()->published()->create();

    EventSummary::query()->create([
        'event_id' => $event->getKey(),
        'name' => $event->name,
        'slug' => $event->slug,
        'visibility' => EventSummary::VISIBILITY_PUBLIC,
        'public_since' => Carbon::now()->subWeek(),
        'attendee_list_visibility' => $attendeeList,
    ]);

    return [$event, RegistrationType::factory()->forEvent($event->getKey())->create()];
}

/** A person known to the registrant read model, by the same event the real projection hears. */
function holdersCasePerson(string $username, bool $listed = true): string
{
    $userId = (string) Str::ulid();

    event(new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: 'Ada '.$username,
        username: $username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: $listed,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    return $userId;
}

function holdersCaseBuyer(RegistrationType $type, string $buyerId): Registration
{
    return Registration::factory()->forType($type)->forRegistrant($buyerId)->confirmed()->create();
}

/** @return list<string> */
function holdersCaseNames(Event $event): array
{
    return PublicAttendees::named($event->getKey())->pluck('username')->all();
}

it('names and counts a holder who did not buy and opted in', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $buyer = holdersCasePerson('buyer');
    $friend = holdersCasePerson('friend');
    $order = holdersCaseBuyer($type, $buyer);
    registrationIssueTicket($order, $friend);

    expect(PublicAttendees::count($event->getKey()))->toBe(1)
        // The buyer's opt-in says nothing about the friend, and the buyer holds no ticket.
        ->and(holdersCaseNames($event))->toBe(['friend']);
});

it('counts a holder who did not opt in and never names them', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $order = holdersCaseBuyer($type, holdersCasePerson('buyer'));
    registrationIssueTicket($order, holdersCasePerson('quiet', listed: false));
    registrationIssueTicket($order, holdersCasePerson('loud'));

    expect(PublicAttendees::count($event->getKey()))->toBe(2)
        ->and(holdersCaseNames($event))->toBe(['loud']);
});

it('does not name a buyer who holds no ticket, though they opted in', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $order = holdersCaseBuyer($type, holdersCasePerson('buyer'));
    registrationIssueTicket($order);

    expect(PublicAttendees::count($event->getKey()))->toBe(1)
        ->and(holdersCaseNames($event))->toBe([]);
});

it('counts a ten-ticket row as two people and eight open tickets, and names only the holders', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $buyer = holdersCasePerson('buyer');
    $row = holdersCaseBuyer($type, $buyer);
    registrationIssueTicket($row, $buyer);
    registrationIssueTicket($row, holdersCasePerson('guest'));

    foreach (range(1, 8) as $ignored) {
        registrationIssueTicket($row);
    }

    expect(PublicAttendees::count($event->getKey()))->toBe(10)
        ->and(holdersCaseNames($event))->toBe(['buyer', 'guest']);
});

it('counts a person holding two tickets of one event once, across two registrations too', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $ada = holdersCasePerson('ada');
    $first = holdersCaseBuyer($type, $ada);
    $second = holdersCaseBuyer($type, holdersCasePerson('other'));
    registrationIssueTicket($first, $ada);
    registrationIssueTicket($first, $ada);
    registrationIssueTicket($second, $ada);

    expect(PublicAttendees::count($event->getKey()))->toBe(1)
        ->and(holdersCaseNames($event))->toBe(['ada']);
});

it('does not count a revoked, an expired or a refunded ticket', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $buyer = holdersCasePerson('buyer');
    $order = holdersCaseBuyer($type, $buyer);
    $live = registrationIssueTicket($order, $buyer);
    $revoked = registrationIssueTicket($order, holdersCasePerson('revoked'));
    $refunded = registrationIssueTicket($order);
    $expired = registrationIssueTicket($order, holdersCasePerson('expired'));

    expect(PublicAttendees::count($event->getKey()))->toBe(4);

    registrationRevokeTicket($order, $revoked);
    registrationRevokeTicket($order, $refunded);
    // Nothing produces `expired` yet, but the backfill announces it if it ever exists.
    event(new AdmissionOwnershipAnnounced(
        admissionId: $expired,
        registrationId: (string) $order->getKey(),
        eventId: (string) $order->event_id,
        brandId: (string) $order->brand_id,
        holderUserId: null,
        buyerUserId: $buyer,
        state: 'expired',
    ));

    expect(HeldTicket::query()->pluck('admission_id')->all())->toBe([$live])
        ->and(PublicAttendees::count($event->getKey()))->toBe(1)
        ->and(holdersCaseNames($event))->toBe(['buyer']);
});

it('does not count a ticket of a registration that is not confirmed, and counts it the moment it is', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $ada = holdersCasePerson('ada');
    $pending = Registration::factory()->forType($type)->forRegistrant($ada)->approved()->create();
    registrationIssueTicket($pending, $ada);

    expect(PublicAttendees::count($event->getKey()))->toBe(0)
        ->and(holdersCaseNames($event))->toBe([]);

    $pending->forceFill(['status' => 'confirmed'])->save();

    expect(PublicAttendees::count($event->getKey()))->toBe(1)
        ->and(holdersCaseNames($event))->toBe(['ada']);
});

it('does not count a crew ticket', function (): void {
    $brand = $this->withBrand();
    [$event] = holdersCaseEvent();
    $volunteer = holdersCasePerson('volunteer');

    event(new AdmissionIssued(
        admissionId: (string) Str::ulid(),
        registrationId: null,
        eventId: $event->getKey(),
        brandId: $brand->getKey(),
        role: 'crew',
        holderUserId: $volunteer,
        issuedAt: now()->toIso8601String(),
    ));

    expect(HeldTicket::query()->count())->toBe(0)
        ->and(PublicAttendees::count($event->getKey()))->toBe(0)
        ->and(holdersCaseNames($event))->toBe([]);
});

it('does not show a person of another event or another brand, and does not name one without a username', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    [$elsewhere, $elsewhereType] = holdersCaseEvent();
    $otherBrand = Brand::factory()->create();
    // Opted in but never told a handle (the replay has not reached them yet).
    $ghost = (string) Str::ulid();
    Registrant::query()->create(['id' => $ghost, 'display_name' => 'Ghost', 'email' => 'ghost@example.test', 'listed' => true]);
    $here = holdersCasePerson('here');
    registrationIssueTicket(holdersCaseBuyer($type, $here), $here);
    registrationIssueTicket(holdersCaseBuyer($type, $ghost), $ghost);

    $there = holdersCasePerson('there');
    registrationIssueTicket(holdersCaseBuyer($elsewhereType, $there), $there);

    // A foreign brand's ticket, announced for an event of its own.
    $foreign = holdersCasePerson('foreign');
    event(new AdmissionIssued(
        admissionId: (string) Str::ulid(),
        registrationId: (string) Str::ulid(),
        eventId: (string) Str::ulid(),
        brandId: $otherBrand->getKey(),
        role: 'visitor',
        holderUserId: $foreign,
        issuedAt: now()->toIso8601String(),
    ));

    expect(holdersCaseNames($event))->toBe(['here'])
        ->and(holdersCaseNames($elsewhere))->toBe(['there'])
        // The ghost holds a ticket and counts; with no handle there is nothing to print.
        ->and(PublicAttendees::count($event->getKey()))->toBe(2);
});

it('keeps the event switch in charge: off hides the card and the page, however many hold tickets', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent('off');
    $ada = holdersCasePerson('ada');
    registrationIssueTicket(holdersCaseBuyer($type, $ada), $ada);

    $this->get('/events/'.$event->slug.'/attendees')->assertNotFound();
    $this->get('/events/'.$event->slug)
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $slot = collect($page->toArray()['props']['slots'])->firstWhere('component', 'registration/EventAttendees');

            expect($slot['props']['listing'])->toBeNull();
        });
});

it('shows the same count on the card and the page, and a holder\'s opt-in takes effect at once', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $buyer = holdersCasePerson('buyer');
    $friend = holdersCasePerson('friend', listed: false);
    $order = holdersCaseBuyer($type, $buyer);
    registrationIssueTicket($order, $buyer);
    registrationIssueTicket($order, $friend);
    registrationIssueTicket($order);

    $card = function () use ($event): array {
        app()->forgetScopedInstances();
        $page = null;
        $this->get('/events/'.$event->slug)->assertInertia(function (AssertableInertia $inertia) use (&$page): void {
            $page = collect($inertia->toArray()['props']['slots'])->firstWhere('component', 'registration/EventAttendees')['props']['listing'];
        });

        return $page;
    };

    $this->get('/events/'.$event->slug.'/attendees')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('listing.count', 3)
        ->where('attendees.total', 1)
        ->where('attendees.data.0.username', 'buyer'));
    expect($card())->toMatchArray(['count' => 3, 'namedCount' => 1]);

    // The friend ticks the box in their profile: Identity says so, the name is there on the next view.
    event(new UserProfileUpdated(
        userId: $friend,
        email: 'friend@example.test',
        displayName: 'Ada friend',
        username: 'friend',
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: true,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    $this->get('/events/'.$event->slug.'/attendees')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('listing.count', 3)
        ->where('attendees.total', 2)
        ->where('attendees.data.0.username', 'buyer')
        ->where('attendees.data.1.username', 'friend'));
    expect($card())->toMatchArray(['count' => 3, 'namedCount' => 2]);
});

it('lets an assignment and a revocation through to the cached count within its thirty seconds', function (): void {
    $brand = $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $order = holdersCaseBuyer($type, holdersCasePerson('buyer'));
    $first = registrationIssueTicket($order);
    registrationIssueTicket($order);

    expect(PublicAttendees::cachedCount($brand->getKey(), $event->getKey()))->toBe(2);

    // Assigning an open ticket to a new person raises the count by nothing, a second person by one.
    $friend = holdersCasePerson('friend');
    $other = holdersCasePerson('other');
    event(new AdmissionIssued(
        admissionId: (string) Str::ulid(),
        registrationId: (string) $order->getKey(),
        eventId: (string) $order->event_id,
        brandId: (string) $order->brand_id,
        role: 'visitor',
        holderUserId: $friend,
        issuedAt: now()->toIso8601String(),
    ));
    registrationRevokeTicket($order, $first);

    expect(PublicAttendees::cachedCount($brand->getKey(), $event->getKey()))->toBe(2)
        ->and(PublicAttendees::count($event->getKey()))->toBe(2);

    $this->travel(31)->seconds();
    registrationIssueTicket($order, $other);

    expect(PublicAttendees::cachedCount($brand->getKey(), $event->getKey()))->toBe(3);
});

it('asks the database the same number of questions for one name as for sixty', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $queries = function (int $holders) use ($event, $type): int {
        $order = holdersCaseBuyer($type, holdersCasePerson('buyer-'.$holders));

        // `$queries(0)` is the warm-up: module gates and features load once per process.
        for ($i = 1; $i <= $holders; $i++) {
            registrationIssueTicket($order, holdersCasePerson(sprintf('p%d-%03d', $holders, $i)));
        }

        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/events/'.$event->slug.'/attendees')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $queries(0);
    $one = $queries(1);
    $sixty = $queries(59);

    expect(PublicAttendees::named($event->getKey())->count())->toBe(60)
        ->and($sixty)->toBe($one);
});

it('moves a merged account\'s held tickets and counts the person once', function (): void {
    $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $survivor = holdersCasePerson('survivor');
    $closed = holdersCasePerson('closed');
    $order = holdersCaseBuyer($type, $survivor);
    registrationIssueTicket($order, $survivor);
    registrationIssueTicket($order, $closed);

    expect(PublicAttendees::count($event->getKey()))->toBe(2);

    event(new AccountsMerged(
        survivingUserId: $survivor,
        mergedUserId: $closed,
        performedByUserId: (string) Str::ulid(),
        mergedAt: now()->toIso8601String(),
    ));

    expect(PublicAttendees::count($event->getKey()))->toBe(1)
        ->and(HeldTicket::query()->where('holder_user_id', $closed)->count())->toBe(0)
        ->and(holdersCaseNames($event))->toBe(['survivor']);
});

it('follows Admission\'s real actions: issue on confirmation, assign a holder, revoke on cancellation', function (): void {
    $brand = $this->withBrand();
    [$event, $type] = holdersCaseEvent();
    $buyer = holdersCasePerson('buyer');
    $friend = holdersCasePerson('friend');
    $order = holdersCaseBuyer($type, $buyer);

    event(new RegistrationConfirmed(
        registrationId: (string) $order->getKey(),
        registrationTypeId: (string) $type->getKey(),
        eventId: (string) $event->getKey(),
        brandId: (string) $brand->getKey(),
        registrantUserId: $buyer,
        confirmedAt: now()->toIso8601String(),
        grants: [['kind' => 'admission', 'role' => 'visitor', 'quantity' => 3, 'resource_type_id' => null, 'resource_type_ids' => null, 'seating_mode' => null]],
    ));

    // Three tickets nobody holds: three, and nobody to name.
    expect(PublicAttendees::count($event->getKey()))->toBe(3)
        ->and(holdersCaseNames($event))->toBe([]);

    $ticket = Admission::withoutBrandScope()->where('registration_id', $order->getKey())->orderBy('id')->firstOrFail();
    app(AssignHolder::class)->handle($ticket, $friend, AssignHolder::ACTOR_MANAGER, $buyer);

    expect(PublicAttendees::count($event->getKey()))->toBe(3)
        ->and(holdersCaseNames($event))->toBe(['friend']);

    app(ActionDispatcher::class)->as(Actor::system('admission:revoke-for-registration'))
        ->dispatch(RevokeAdmissionsForRegistration::class, registrationId: (string) $order->getKey());

    expect(PublicAttendees::count($event->getKey()))->toBe(0)
        ->and(HeldTicket::query()->count())->toBe(0);
});
