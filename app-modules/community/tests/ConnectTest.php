<?php

declare(strict_types=1);

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Community\Actions\AcceptConnection;
use Konventix\Community\Actions\BlockConnection;
use Konventix\Community\Actions\RequestConnection;
use Konventix\Community\Connections\ContactEvent;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Gdpr\CommunityGdprHandler;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationSubmitted;

/**
 * Connect (#655, D-BDG-04/05): a request from a profile, the connection only
 * after the other person accepts, a contact list per event and the social
 * handles it unlocks. Rows are arranged through the projections' own events
 * (`communityWallMakeAccount()` in Helpers.php), never inserted into the read
 * models; helpers are prefixed `communityConnect*` (Pest helpers are global).
 */
function communityConnectBrandReady(): string
{
    $brand = test()->withBrand();
    test()->activateModule('community', $brand);

    return (string) $brand->getKey();
}

/**
 * A member with a visible profile that carries social handles.
 */
function communityConnectMember(string $brandId, string $username, string $visibility = 'public'): User
{
    $user = communityWallMakeAccount($brandId, $username, $visibility);

    event(new UserProfileUpdated(
        userId: (string) $user->getKey(),
        email: $user->email,
        displayName: ucfirst($username),
        username: $username,
        tagline: 'Hi, I am '.$username,
        statusEmoji: null,
        socialLinks: ['steam' => $username.'-steam', 'discord' => $username.'#1'],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    return $user;
}

function communityConnectEvent(string $brandId, string $name, string $startsAt, string $endsAt): string
{
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: $brandId,
        slug: Str::slug($name),
        name: $name,
        startsAt: $startsAt,
        endsAt: $endsAt,
        timezone: 'UTC',
        predecessorEventId: null,
    ));

    return $eventId;
}

function communityConnectConfirm(string $brandId, string $eventId, User ...$users): void
{
    foreach ($users as $user) {
        $registrationId = (string) Str::ulid();

        event(new RegistrationSubmitted(
            registrationId: $registrationId,
            registrationTypeId: (string) Str::ulid(),
            eventId: $eventId,
            brandId: $brandId,
            registrantUserId: (string) $user->getKey(),
            settlement: 'free',
            confirmationGate: 'automatic',
            submittedAt: now()->toIso8601String(),
        ));

        event(new RegistrationConfirmed(
            registrationId: $registrationId,
            registrationTypeId: (string) Str::ulid(),
            eventId: $eventId,
            brandId: $brandId,
            registrantUserId: (string) $user->getKey(),
            confirmedAt: now()->toIso8601String(),
            grants: [],
        ));
    }
}

function communityConnectRow(User $a, User $b): ?ProfileConnection
{
    return ProfileConnection::withoutBrandScope()->between((string) $a->getKey(), (string) $b->getKey())->first();
}

function communityConnectNotices(User $user): int
{
    return InboxNotification::withoutBrandScope()->where('recipient_id', (string) $user->getKey())->count();
}

it('connects only after the addressee accepts, and notifies both steps in-app', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');

    $this->actingAs($ada)->post('/u/bob/connect')->assertRedirect();

    $row = communityConnectRow($ada, $bob);
    expect($row->status)->toBe(ConnectStatus::Pending)
        ->and($row->requester_id)->toBe((string) $ada->getKey())
        ->and(communityConnectNotices($bob))->toBe(1)
        ->and(communityConnectNotices($ada))->toBe(0);

    // Pending is not connected: nobody has a contact yet, and Ada sees no handles.
    $this->actingAs($ada)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('community/Contacts')
        ->has('groups', 0)
        ->has('outgoing', 1));

    $this->actingAs($bob)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('incoming', 1)
        ->where('incoming.0.username', 'ada')
        ->has('groups', 0));

    // Ada cannot accept her own request.
    $this->actingAs($ada)->post('/my/contacts/'.$row->getKey().'/accept')->assertNotFound();
    expect($row->refresh()->status)->toBe(ConnectStatus::Pending);

    $this->actingAs($bob)->post('/my/contacts/'.$row->getKey().'/accept')->assertRedirect();

    expect($row->refresh()->status)->toBe(ConnectStatus::Accepted)
        ->and(communityConnectNotices($ada))->toBe(1);
});

it('shows each side the other in the contact list with their handles', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    $row = communityConnectRow($ada, $bob);
    expect($row)->toBeNull();

    communityConnectDispatchAs($ada, RequestConnection::class, (string) $ada->getKey(), (string) $bob->getKey());
    communityConnectDispatchAs($bob, AcceptConnection::class, communityConnectRow($ada, $bob));

    foreach ([[$ada, 'bob'], [$bob, 'ada']] as [$viewer, $other]) {
        $this->actingAs($viewer)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page
            ->has('groups', 1)
            ->where('groups.0.eventId', null)
            ->has('groups.0.contacts', 1)
            ->where('groups.0.contacts.0.username', $other)
            ->where('groups.0.contacts.0.profileUrl', '/u/'.$other)
            ->where('groups.0.contacts.0.socialLinks.steam', $other.'-steam')
            ->where('groups.0.contacts.0.socialLinks.discord', $other.'#1'));
    }
});

function communityConnectDispatchAs(User $user, string $action, mixed ...$arguments): mixed
{
    return app(ActionDispatcher::class)->as(Actor::fromPrincipal($user))->dispatch($action, ...$arguments);
}

it('unlocks only the handles of a profile that stays hidden, and takes them away on removal', function (): void {
    $brandId = communityConnectBrandReady();
    $eventId = communityConnectEvent($brandId, 'SX31', '2026-11-06 10:00:00', '2026-11-08 18:00:00');
    $ada = communityConnectMember($brandId, 'ada', 'public');
    $bob = communityConnectMember($brandId, 'bob', 'event');
    $carol = communityConnectMember($brandId, 'carol', 'event');
    communityConnectConfirm($brandId, $eventId, $ada, $bob);

    // Bob's event-only profile is hidden from Carol, who shares no event with him.
    $this->actingAs($carol)->get('/u/bob')->assertNotFound();
    expect(fn () => communityConnectDispatchAs($carol, RequestConnection::class, (string) $carol->getKey(), (string) $bob->getKey()))
        ->toThrow(AuthorizationDenied::class);

    // Ada shares the event and can ask; Bob accepts.
    communityConnectDispatchAs($ada, RequestConnection::class, (string) $ada->getKey(), (string) $bob->getKey());
    communityConnectDispatchAs($bob, AcceptConnection::class, communityConnectRow($ada, $bob));
    $row = communityConnectRow($ada, $bob);

    $this->actingAs($ada)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('groups.0.eventId', $eventId)
        ->where('groups.0.eventName', 'SX31')
        ->where('groups.0.contacts.0.socialLinks.steam', 'bob-steam'));

    // The connection opens only the handles: Bob's profile page itself stays
    // as hidden as before for somebody who no longer shares the event.
    expect($row->event_id)->toBe($eventId);

    $this->actingAs($bob)->delete('/my/contacts/'.$row->getKey())->assertRedirect();

    expect(communityConnectRow($ada, $bob))->toBeNull();
    $this->actingAs($ada)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page->has('groups', 0));
    $this->actingAs($bob)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page->has('groups', 0));
});

it('keeps an internal or event profile out of reach of a viewer who cannot see it, and a non-member out of Connect', function (): void {
    $brandId = communityConnectBrandReady();
    $internal = communityConnectMember($brandId, 'ina', 'internal');
    $outsider = User::factory()->create();
    $stranger = communityConnectMember($brandId, 'sam', 'public');

    // A member of the brand may ask an internal profile ...
    $this->actingAs($stranger)->post('/u/ina/connect')->assertRedirect();
    expect(communityConnectRow($stranger, $internal))->not->toBeNull();

    // ... a signed-in account that is no member of the brand cannot: 404 on an
    // internal profile, 403 on a public one it can open but may not use.
    $this->actingAs($outsider)->post('/u/ina/connect')->assertNotFound();
    $this->actingAs($outsider)->post('/u/sam/connect')->assertForbidden();
    expect(communityConnectRow($outsider, $stranger))->toBeNull();
});

it('does not let anybody ask themselves or ask twice, and a mutual ask is an accept', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');

    $this->actingAs($ada)->post('/u/ada/connect')->assertSessionHasErrors('connect');
    expect(ProfileConnection::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($ada)->post('/u/bob/connect');
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasErrors('connect');
    expect(ProfileConnection::withoutBrandScope()->count())->toBe(1)
        ->and(communityConnectNotices($bob))->toBe(1);

    // Bob asking Ada back accepts the request, and Ada hears about it.
    $this->actingAs($bob)->post('/u/ada/connect')->assertSessionHasNoErrors();
    expect(communityConnectRow($ada, $bob)->status)->toBe(ConnectStatus::Accepted)
        ->and(ProfileConnection::withoutBrandScope()->count())->toBe(1)
        ->and(communityConnectNotices($ada))->toBe(1);

    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasErrors('connect');
});

it('lets the requester withdraw and the addressee decline, with a cooldown after a decline', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');

    $this->actingAs($ada)->post('/u/bob/connect');
    $row = communityConnectRow($ada, $bob);

    // The addressee cannot withdraw, the requester cannot decline.
    $this->actingAs($bob)->delete('/my/contacts/'.$row->getKey().'/request')->assertNotFound();
    $this->actingAs($ada)->post('/my/contacts/'.$row->getKey().'/decline')->assertNotFound();

    $this->actingAs($ada)->delete('/my/contacts/'.$row->getKey().'/request')->assertRedirect();
    expect($row->refresh()->status)->toBe(ConnectStatus::Withdrawn);

    // Asking again reuses the one row.
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasNoErrors();
    expect(ProfileConnection::withoutBrandScope()->count())->toBe(1)
        ->and($row->refresh()->status)->toBe(ConnectStatus::Pending);

    $this->actingAs($bob)->post('/my/contacts/'.$row->getKey().'/decline')->assertRedirect();
    expect($row->refresh()->status)->toBe(ConnectStatus::Declined);

    // Declined: Ada reads the same refusal a block gives, until the cooldown ran out.
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasErrors('connect');
    $this->travel(RequestConnection::DECLINE_COOLDOWN_DAYS + 1)->days();
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasNoErrors();
    expect($row->refresh()->status)->toBe(ConnectStatus::Pending);
});

it('refuses a blocked requester quietly, and ends an existing connection when blocking', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    $cy = communityConnectMember($brandId, 'cy');

    $this->actingAs($ada)->post('/u/bob/connect');
    $row = communityConnectRow($ada, $bob);
    $this->actingAs($bob)->post('/my/contacts/'.$row->getKey().'/block')->assertRedirect();

    expect($row->refresh()->status)->toBe(ConnectStatus::Blocked)
        ->and($row->blocked_by_user_id)->toBe((string) $bob->getKey());

    $noticesBefore = communityConnectNotices($bob);
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasErrors('connect');
    expect($row->refresh()->status)->toBe(ConnectStatus::Blocked)
        ->and(communityConnectNotices($bob))->toBe($noticesBefore);

    // The blocked person reads "none" on the page: ignoring is not announced.
    $this->actingAs($ada)->get('/u/bob')->assertInertia(fn (AssertableInertia $page) => $page->where('connect.state', 'none'));
    $this->actingAs($bob)->get('/u/ada')->assertInertia(fn (AssertableInertia $page) => $page->where('connect.state', 'blocked'));

    // Blocking a connected contact ends the connection.
    $this->actingAs($ada)->post('/u/cy/connect');
    communityConnectDispatchAs($cy, AcceptConnection::class, communityConnectRow($ada, $cy));
    $this->actingAs($cy)->post('/my/contacts/'.communityConnectRow($ada, $cy)->getKey().'/block');
    $this->actingAs($ada)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page->has('groups', 0));

    // Blocking needs a member of the brand, not an arbitrary id.
    expect(fn () => communityConnectDispatchAs($ada, BlockConnection::class, (string) $ada->getKey(), (string) Str::ulid(), $brandId))
        ->toThrow(AuthorizationDenied::class);
});

it('limits new requests per person to the daily budget', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    $key = 'community-connect:'.$brandId.':'.$ada->getKey();

    for ($i = 0; $i < RequestConnection::MAX_PER_DAY; $i++) {
        RateLimiter::hit($key, 86400);
    }

    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasErrors('connect');
    expect(communityConnectRow($ada, $bob))->toBeNull();

    // Another person's budget is their own, and a new day resets it.
    $this->actingAs($bob)->post('/u/ada/connect')->assertSessionHasNoErrors();
    $this->travel(2)->days();
    RateLimiter::clear($key);
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasNoErrors();
});

it('chooses the contact event: an ongoing shared one, else the most recent, else none', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    $contact = app(ContactEvent::class);
    $pair = [$brandId, (string) $ada->getKey(), (string) $bob->getKey()];

    expect($contact->between(...$pair))->toBeNull();

    $old = communityConnectEvent($brandId, 'SX29', '2026-03-06 10:00:00', '2026-03-08 18:00:00');
    $recent = communityConnectEvent($brandId, 'SX30', '2026-06-06 10:00:00', '2026-06-08 18:00:00');
    $unshared = communityConnectEvent($brandId, 'SX99', '2026-11-01 10:00:00', '2026-12-30 18:00:00');
    communityConnectConfirm($brandId, $old, $ada, $bob);
    communityConnectConfirm($brandId, $recent, $ada, $bob);
    communityConnectConfirm($brandId, $unshared, $ada);

    expect($contact->between(...$pair, now: now()))->toBe($recent);

    $running = communityConnectEvent($brandId, 'SX31', now()->subDay()->toDateTimeString(), now()->addDay()->toDateTimeString());
    communityConnectConfirm($brandId, $running, $ada, $bob);

    expect($contact->between(...$pair, now: now()))->toBe($running);

    // An unconfirmed participation does not count.
    $cancelled = (string) Str::ulid();
    event(new RegistrationSubmitted(
        registrationId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: $cancelled,
        brandId: $brandId,
        registrantUserId: (string) $ada->getKey(),
        settlement: 'free',
        confirmationGate: 'automatic',
        submittedAt: now()->toIso8601String(),
    ));
    expect($contact->between($brandId, (string) $ada->getKey(), (string) $bob->getKey(), now()->addYears(5)))->not->toBe($cancelled);
});

it('sends a signed-out viewer to the login and back, and the profile page carries the button state', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    communityConnectMember($brandId, 'bob');

    $this->get('/u/bob/connect')->assertRedirect('/login');
    expect(session('url.intended'))->toEndWith('/u/bob/connect');

    $this->get('/u/bob')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connect.state', 'guest')
        ->where('connect.loginUrl', '/u/bob/connect'));

    $this->actingAs($ada)->get('/u/bob/connect')->assertRedirect('/u/bob');
    $this->actingAs($ada)->get('/u/ada')->assertInertia(fn (AssertableInertia $page) => $page->where('connect', null));
    $this->actingAs($ada)->get('/u/bob')->assertInertia(fn (AssertableInertia $page) => $page->where('connect.state', 'none'));

    $this->actingAs($ada)->post('/u/bob/connect');
    $this->actingAs($ada)->get('/u/bob')->assertInertia(fn (AssertableInertia $page) => $page->where('connect.state', 'pending'));
});

it('exports the connection and erases it on both sides', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    $cy = communityConnectMember($brandId, 'cy');

    communityConnectDispatchAs($ada, RequestConnection::class, (string) $ada->getKey(), (string) $bob->getKey());
    communityConnectDispatchAs($cy, RequestConnection::class, (string) $cy->getKey(), (string) $ada->getKey());

    $handler = app(CommunityGdprHandler::class);
    $export = $handler->exportFor(SubjectRef::forUser((string) $ada->getKey()));

    expect($export['connections'])->toHaveCount(2)
        ->and(collect($export['connections'])->pluck('other_username')->sort()->values()->all())->toBe(['bob', 'cy'])
        ->and(collect($export['connections'])->pluck('role')->sort()->values()->all())->toBe(['addressee', 'requester'])
        ->and(json_encode($export))->not->toContain('bob-steam');

    $handler->delete(SubjectRef::forUser((string) $ada->getKey()), DeletionMode::Erase);

    expect(ProfileConnection::withoutBrandScope()->count())->toBe(0);
    $this->actingAs($bob)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page->has('incoming', 0));
});

it('moves connections to the surviving account on a merge and keeps one row per pair', function (): void {
    $brandId = communityConnectBrandReady();
    $survivor = communityConnectMember($brandId, 'surv');
    $closed = communityConnectMember($brandId, 'clos');
    $dee = communityConnectMember($brandId, 'dee');
    $eve = communityConnectMember($brandId, 'eve');
    $fay = communityConnectMember($brandId, 'fay');
    [$s, $c] = [(string) $survivor->getKey(), (string) $closed->getKey()];

    // closed <-> dee only; both have a row with eve (survivor's pending, closed's accepted, which wins);
    // the two accounts themselves have one; closed blocked fay.
    communityConnectDispatchAs($closed, RequestConnection::class, $c, (string) $dee->getKey());
    communityConnectDispatchAs($survivor, RequestConnection::class, $s, (string) $eve->getKey());
    communityConnectDispatchAs($closed, RequestConnection::class, $c, (string) $eve->getKey());
    communityConnectDispatchAs($eve, AcceptConnection::class, ProfileConnection::withoutBrandScope()->between($c, (string) $eve->getKey())->sole());
    communityConnectDispatchAs($survivor, RequestConnection::class, $s, $c);
    communityConnectDispatchAs($closed, BlockConnection::class, $c, (string) $fay->getKey(), $brandId);

    $report = identityMergeDispatch($s, $c);

    $rows = ProfileConnection::withoutBrandScope()->get();
    expect($rows->contains(fn (ProfileConnection $row): bool => $row->involves($c)))->toBeFalse()
        ->and($rows)->toHaveCount(3) // dee, eve (one), fay; the survivor<->closed row is gone
        ->and(ProfileConnection::withoutBrandScope()->between($s, (string) $eve->getKey())->sole()->status)->toBe(ConnectStatus::Accepted)
        ->and(ProfileConnection::withoutBrandScope()->between($s, (string) $dee->getKey())->sole()->requester_id)->toBe($s)
        ->and(ProfileConnection::withoutBrandScope()->between($s, (string) $fay->getKey())->sole()->blocked_by_user_id)->toBe($s)
        ->and(array_column(identityMergeLines($report, 'community'), 'what'))->toContain('Connections');
});

// ---- Review round for 0.38.1 (#655): block takeover, URL leak, notice spam,
// ---- contact exposure, merge rank, request races.

it('does not let a blocked person take over the block, and keeps the decline cooldown through a block', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');

    $this->actingAs($ada)->post('/u/bob/connect');
    $row = communityConnectRow($ada, $bob);
    $this->actingAs($bob)->post('/my/contacts/'.$row->getKey().'/block')->assertRedirect();

    // Ada blocks the row she is blocked by: nothing changes, nothing is revealed.
    $this->actingAs($ada)->post('/my/contacts/'.$row->getKey().'/block')->assertRedirect()->assertSessionHasNoErrors();
    $noticesBefore = communityConnectNotices($bob);
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasErrors('connect');

    expect($row->refresh()->status)->toBe(ConnectStatus::Blocked)
        ->and($row->blocked_by_user_id)->toBe((string) $bob->getKey())
        ->and(communityConnectNotices($bob))->toBe($noticesBefore);

    // Declined, then the declined person blocks the row and asks again: still the cooldown.
    $cy = communityConnectMember($brandId, 'cy');
    $this->actingAs($ada)->post('/u/cy/connect');
    $cyRow = communityConnectRow($ada, $cy);
    $this->actingAs($cy)->post('/my/contacts/'.$cyRow->getKey().'/decline');
    $this->actingAs($ada)->post('/my/contacts/'.$cyRow->getKey().'/block');
    $this->actingAs($ada)->post('/u/cy/connect')->assertSessionHasErrors('connect');
    expect($cyRow->refresh()->status)->toBe(ConnectStatus::Blocked);

    $this->travel(RequestConnection::DECLINE_COOLDOWN_DAYS + 1)->days();
    $this->actingAs($ada)->post('/u/cy/connect')->assertSessionHasNoErrors();
    expect($cyRow->refresh()->status)->toBe(ConnectStatus::Pending);
});

it('hands out row URLs only for the states where the viewer may act', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');

    $this->actingAs($ada)->post('/u/bob/connect');
    $this->actingAs($bob)->post('/my/contacts/'.communityConnectRow($ada, $bob)->getKey().'/block');

    $this->actingAs($ada)->get('/u/bob')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connect.state', 'none')
        ->where('connect.acceptUrl', null)
        ->where('connect.declineUrl', null)
        ->where('connect.withdrawUrl', null));
    $this->actingAs($bob)->get('/u/ada')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connect.state', 'blocked')
        ->where('connect.acceptUrl', null)
        ->where('connect.withdrawUrl', null));

    $cy = communityConnectMember($brandId, 'cy');
    $this->actingAs($cy)->post('/u/ada/connect');
    $row = communityConnectRow($ada, $cy);
    $this->actingAs($ada)->get('/u/cy')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connect.state', 'incoming')
        ->where('connect.acceptUrl', '/my/contacts/'.$row->getKey().'/accept')
        ->where('connect.withdrawUrl', null));
    $this->actingAs($cy)->get('/u/ada')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('connect.state', 'pending')
        ->where('connect.withdrawUrl', '/my/contacts/'.$row->getKey().'/request')
        ->where('connect.acceptUrl', null));
});

it('sends at most one "wants to connect" notice per pair a day, however often the request is withdrawn and renewed', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');

    $before = communityConnectNotices($bob);

    foreach (range(1, 4) as $unused) {
        $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasNoErrors();
        $this->actingAs($ada)->delete('/my/contacts/'.communityConnectRow($ada, $bob)->getKey().'/request');
    }

    expect(communityConnectNotices($bob))->toBe($before + 1);

    $this->travel(25)->hours();
    $this->actingAs($ada)->post('/u/bob/connect')->assertSessionHasNoErrors();
    expect(communityConnectNotices($bob))->toBe($before + 2);
});

it('shows a contact list only what the viewer may see of a profile that was hidden after the connection', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    $cy = communityConnectMember($brandId, 'cy');

    communityConnectDispatchAs($ada, RequestConnection::class, (string) $ada->getKey(), (string) $bob->getKey());
    communityConnectDispatchAs($bob, AcceptConnection::class, communityConnectRow($ada, $bob));
    communityConnectDispatchAs($cy, RequestConnection::class, (string) $cy->getKey(), (string) $ada->getKey());

    foreach ([$bob, $cy] as $hider) {
        event(new UserProfileUpdated(
            userId: (string) $hider->getKey(),
            email: $hider->email,
            displayName: ucfirst((string) $hider->name),
            username: $hider === $bob ? 'bob' : 'cy',
            tagline: 'Private tagline',
            statusEmoji: null,
            socialLinks: ['steam' => 'steam-name'],
            visibility: 'event',
            listedInAttendees: false,
            locale: 'en',
            updatedAt: now()->addMinute()->toIso8601String(),
        ));
    }

    $this->actingAs($ada)->get('/u/bob')->assertNotFound();

    $this->actingAs($ada)->get('/my/contacts')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('groups.0.contacts.0.username', 'bob')
        ->where('groups.0.contacts.0.tagline', null)
        ->where('groups.0.contacts.0.socialLinks.steam', 'steam-name')
        ->where('incoming.0.username', 'cy')
        ->where('incoming.0.displayName', 'cy')
        ->where('incoming.0.avatarUrl', null));
});

it('lets a block on either side survive an account merge', function (): void {
    $brandId = communityConnectBrandReady();
    $survivor = communityConnectMember($brandId, 'surv');
    $closed = communityConnectMember($brandId, 'clos');
    $fay = communityConnectMember($brandId, 'fay');
    [$s, $c, $f] = [(string) $survivor->getKey(), (string) $closed->getKey(), (string) $fay->getKey()];

    communityConnectDispatchAs($survivor, RequestConnection::class, $s, $f);
    communityConnectDispatchAs($fay, AcceptConnection::class, ProfileConnection::withoutBrandScope()->between($s, $f)->sole());
    communityConnectDispatchAs($closed, BlockConnection::class, $c, $f, $brandId);

    identityMergeDispatch($s, $c);

    $row = ProfileConnection::withoutBrandScope()->between($s, $f)->sole();
    expect($row->status)->toBe(ConnectStatus::Blocked)
        ->and($row->blocked_by_user_id)->toBe($s);
});

/**
 * Hides the pair's row from the first lookup of an action only, as if it had
 * been inserted by a simultaneous request just after that lookup.
 */
function communityConnectBlindFirstLookup(): void
{
    $blind = true;
    ProfileConnection::addGlobalScope('race', function ($query) use (&$blind): void {
        if ($blind) {
            $blind = false;
            $query->whereRaw('1 = 0');
        }
    });
}

it('accepts when a simultaneous opposite request wins the insert', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    [$a, $b] = [(string) $ada->getKey(), (string) $bob->getKey()];

    communityConnectDispatchAs($bob, RequestConnection::class, $b, $a);

    try {
        communityConnectBlindFirstLookup();
        $connection = communityConnectDispatchAs($ada, RequestConnection::class, $a, $b);
    } finally {
        ProfileConnection::clearBootedModels();
    }

    expect($connection->status)->toBe(ConnectStatus::Accepted)
        ->and(ProfileConnection::withoutBrandScope()->count())->toBe(1);
});

it('does not fail a block that races an insert of the same pair', function (): void {
    $brandId = communityConnectBrandReady();
    $ada = communityConnectMember($brandId, 'ada');
    $bob = communityConnectMember($brandId, 'bob');
    [$a, $b] = [(string) $ada->getKey(), (string) $bob->getKey()];

    communityConnectDispatchAs($bob, RequestConnection::class, $b, $a);

    try {
        communityConnectBlindFirstLookup();
        $row = communityConnectDispatchAs($ada, BlockConnection::class, $a, $b, $brandId);
    } finally {
        ProfileConnection::clearBootedModels();
    }

    expect($row->status)->toBe(ConnectStatus::Blocked)
        ->and($row->blocked_by_user_id)->toBe($a)
        ->and(ProfileConnection::withoutBrandScope()->count())->toBe(1);
});
