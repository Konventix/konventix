<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Community\Actions\HideProfile;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Models\SeatPerson;

/**
 * The seat card's per-viewer half (D-RES-18, ADR-0093):
 * `GET /my/seatplans/{event}/{plan}/profile-links?handles[]=…` tells a signed-in
 * viewer which of the handles on the public plan's card they may open a profile
 * of. The cached occupancy keeps its guest links; this endpoint resolves the
 * rest the way the attendee list does (ADR-0052: public, brand members, same
 * event; a profile hidden by moderation never), and only for handles the plan's
 * cached occupancy already names.
 *
 * Rows are arranged by emitting the same events the real system does, never by
 * inserting read-model rows. Helpers prefixed `seatLinks` (process-global,
 * `.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();
});

/**
 * A person who may be named and whose profile Community knows: a real account
 * with a real name and e-mail (so a leak would show), registered, with a
 * profile at the given audience and, unless told otherwise, a member row.
 *
 * @return array{user: User, id: string, handle: string}
 */
function seatLinksPerson(Brand $brand, string $handle, string $visibility = 'internal', bool $shares = true, bool $member = true): array
{
    $user = User::factory()->create([
        'name' => 'Real '.Str::ucfirst($handle),
        'email' => $handle.'@private-mail.example',
        'username' => $handle,
        'show_seat_publicly' => $shares,
    ]);
    $id = (string) $user->getKey();

    event(new UserRegistered(
        userId: $id,
        brandId: (string) $brand->getKey(),
        email: $user->email,
        displayName: $user->name,
        username: $handle,
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));
    event(new UserProfileUpdated(
        userId: $id,
        email: $user->email,
        displayName: $user->name,
        username: $handle,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: $visibility,
        listedInAttendees: false,
        locale: null,
        updatedAt: now()->toIso8601String(),
        showSeatPublicly: $shares,
    ));

    if ($member) {
        seatLinksMembership($brand, $id);
    }

    return ['user' => $user, 'id' => $id, 'handle' => $handle];
}

function seatLinksMembership(Brand $brand, string $userId): void
{
    event(new BrandMembershipProfileUpdated(
        userId: $userId,
        brandId: (string) $brand->getKey(),
        avatarUrl: null,
        bannerUrl: null,
        firstSeenAt: now()->subDays(3)->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    ));
}

/** A signed-in account that is a member of the brand (Community's `internal` audience). */
function seatLinksMember(Brand $brand): User
{
    $user = User::factory()->create();
    seatLinksMembership($brand, (string) $user->getKey());

    return $user;
}

/** The account has a confirmed registration for the event (Community's `event` audience). */
function seatLinksAttends(Brand $brand, string $eventId, string $userId): void
{
    $registrationId = (string) Str::ulid();

    event(new RegistrationSubmitted(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        registrantUserId: $userId,
        settlement: 'free',
        confirmationGate: 'automatic',
        submittedAt: now()->toIso8601String(),
    ));
    event(new RegistrationConfirmed(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        registrantUserId: $userId,
        confirmedAt: now()->toIso8601String(),
        grants: [],
    ));
}

/**
 * A scene whose event lets names show and whose places are taken by the given
 * people, one each, in order.
 *
 * @param  list<array{user: User, id: string, handle: string}>  $people
 * @return array{eventId: string, plan: Plan, places: list<Konventix\Resources\Models\Resource>, type: ResourceType}
 */
function seatLinksScene(Brand $brand, array $people, int $extraPlaces = 1, bool $namesOn = true): array
{
    $scene = seatplanBlockScene($brand, places: count($people) + $extraPlaces);

    if ($namesOn) {
        event(new EventSeatNamesPolicyChanged(eventId: $scene['eventId'], brandId: $brand->getKey(), seatNamesPublic: true));
    }

    $window = seatingWindow($scene['eventId'], $brand->getKey());

    foreach ($people as $index => $person) {
        $registrationId = (string) Str::ulid();
        $claim = seatingClaim($scene['eventId'], $registrationId, $person['id'], [$scene['type']->id]);
        seatingBooking($scene['places'][$index], $window, $registrationId, $claim);
    }

    return $scene;
}

/** @param  list<string>  $handles */
function seatLinksUrl(array $scene, array $handles): string
{
    return '/my/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/profile-links?'.http_build_query(['handles' => $handles]);
}

/**
 * @param  list<string>  $handles
 * @return array<string, string|null>
 */
function seatLinksAsk(object $test, User $viewer, array $scene, array $handles): array
{
    return $test->actingAs($viewer)->getJson(seatLinksUrl($scene, $handles))->assertOk()->json('links');
}

it('is for signed-in viewers only: a guest is refused and never learns anything', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $scene = seatLinksScene($brand, [$public]);

    $this->getJson(seatLinksUrl($scene, ['public-pia']))->assertUnauthorized();
});

it('resolves each handle by the profile\'s own audience for the viewer: public, brand members, the same event, nobody else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $internal = seatLinksPerson($brand, 'internal-ida', 'internal');
    $together = seatLinksPerson($brand, 'event-eve', 'event');
    $apart = seatLinksPerson($brand, 'event-ole', 'event');
    $hidden = seatLinksPerson($brand, 'hidden-hal', 'public');
    $people = [$public, $internal, $together, $apart, $hidden];
    $scene = seatLinksScene($brand, $people);
    $handles = array_column($people, 'handle');

    // A member who shares the event with one of the `event` profiles.
    $member = seatLinksMember($brand);
    seatLinksAttends($brand, $scene['eventId'], $member->getKey());
    seatLinksAttends($brand, $scene['eventId'], $together['id']);
    // Somebody signed in who belongs to the brand in no way Community knows of.
    $stranger = User::factory()->create();

    // The moderator hides one profile: it is nobody's to open, whatever its audience.
    app(HideProfile::class)->handle($hidden['id'], (string) $brand->getKey(), 'Insulting tagline', (string) $stranger->getKey());

    expect(seatLinksAsk($this, $member, $scene, $handles))->toBe([
        'public-pia' => '/u/public-pia',
        'internal-ida' => '/u/internal-ida',
        'event-eve' => '/u/event-eve',
        'event-ole' => null,
        'hidden-hal' => null,
    ])->and(seatLinksAsk($this, $stranger, $scene, $handles))->toBe([
        'public-pia' => '/u/public-pia',
        'internal-ida' => null,
        'event-eve' => null,
        'event-ole' => null,
        'hidden-hal' => null,
    ]);
});

it('hands a viewer more than the guest link of the shared occupancy, and never less', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $internal = seatLinksPerson($brand, 'internal-ida', 'internal');
    $scene = seatLinksScene($brand, [$public, $internal]);
    $member = seatLinksMember($brand);

    $guest = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/occupancy')->assertOk()->json('names');
    $viewer = seatLinksAsk($this, $member, $scene, ['public-pia', 'internal-ida']);
    $guestLinks = collect($guest)->mapWithKeys(fn (array $name): array => [$name['username'] => $name['profileUrl']])->all();

    expect($guestLinks)->toBe(['public-pia' => '/u/public-pia', 'internal-ida' => null])
        ->and($viewer)->toBe(['public-pia' => '/u/public-pia', 'internal-ida' => '/u/internal-ida']);
});

it('gives no link at all while Community is off for the brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $scene = seatLinksScene($brand, [$public]);

    expect(seatLinksAsk($this, User::factory()->create(), $scene, ['public-pia']))->toBe(['public-pia' => null]);
});

it('answers only for handles the plan\'s cached occupancy already names, and omits everyone else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $seated = seatLinksPerson($brand, 'seated-sam', 'public');
    // Opted in and open to the world, but on no place of this plan.
    seatLinksPerson($brand, 'standing-stu', 'public');
    // On a place of another event's plan.
    $elsewhere = seatLinksPerson($brand, 'elsewhere-eli', 'public');
    seatLinksScene($brand, [$elsewhere]);
    // On this plan, but did not opt in.
    $shy = seatLinksPerson($brand, 'shy-sue', 'public', shares: false);
    $scene = seatLinksScene($brand, [$seated, $shy]);
    $viewer = seatLinksMember($brand);

    $links = seatLinksAsk($this, $viewer, $scene, ['seated-sam', 'standing-stu', 'elsewhere-eli', 'shy-sue', 'nobody-at-all']);

    // Omitted, not marked "no link": "not on this plan" and "not openable" are not told apart.
    expect($links)->toBe(['seated-sam' => '/u/seated-sam']);
});

it('answers nothing while the event has not switched names on, whoever has opted in', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $scene = seatLinksScene($brand, [$public], namesOn: false);

    $response = $this->actingAs(seatLinksMember($brand))->getJson(seatLinksUrl($scene, ['public-pia']))->assertOk();

    // `{}` on the wire, not `[]`: the client reads a map.
    expect($response->getContent())->toContain('"links":{}');
});

it('takes a withdrawn consent into account at once: the handle is gone from the occupancy and so from the answer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $scene = seatLinksScene($brand, [$public]);
    $viewer = seatLinksMember($brand);

    expect(seatLinksAsk($this, $viewer, $scene, ['public-pia']))->toBe(['public-pia' => '/u/public-pia']);

    event(new UserProfileUpdated(
        userId: $public['id'],
        email: $public['user']->email,
        displayName: $public['user']->name,
        username: 'public-pia',
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'public',
        listedInAttendees: false,
        locale: null,
        updatedAt: now()->toIso8601String(),
        showSeatPublicly: false,
    ));

    expect(seatLinksAsk($this, $viewer, $scene, ['public-pia']))->toBe([]);
});

it('gives a handle that two accounts claim no link rather than the wrong person\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $first = seatLinksPerson($brand, 'twin', 'public');
    $scene = seatLinksScene($brand, [$first]);
    // A second row for the same handle, as a rename in flight would leave.
    $second = (string) Str::ulid();
    SeatPerson::query()->create(['user_id' => $second, 'username' => 'twin', 'shows_seat_publicly' => true]);

    expect(seatLinksAsk($this, seatLinksMember($brand), $scene, ['twin']))->toBe(['twin' => null]);
});

it('resolves the handle of a picked seat in a booked row like any other', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $mate = seatLinksPerson($brand, 'mate-max', 'internal');
    $scene = rowDisplayScene($brand, places: 3);
    event(new EventSeatNamesPolicyChanged(eventId: $scene['eventId'], brandId: $brand->getKey(), seatNamesPublic: true));
    $take = rowDisplayTake($scene, groupName: 'Clan Alpha');
    rowDisplayPick($take, 0, $mate['id']);

    expect(seatLinksAsk($this, seatLinksMember($brand), $scene, ['mate-max']))->toBe(['mate-max' => '/u/mate-max'])
        ->and(seatLinksAsk($this, User::factory()->create(), $scene, ['mate-max']))->toBe(['mate-max' => null]);
});

it('refuses a plan the public may not see, like the plan answers do', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $viewer = seatLinksMember($brand);
    $draft = seatplanBlockScene($brand, listed: false);
    $unpublished = seatplanBlockScene($brand, published: false);
    $listed = seatplanBlockScene($brand);

    $cases = [
        'event not listed' => $draft,
        'plan not published' => $unpublished,
        'unknown plan' => [...$listed, 'plan' => (object) ['id' => (string) Str::ulid()]],
    ];

    foreach ($cases as $case => $scene) {
        $this->actingAs($viewer)->getJson(seatLinksUrl($scene, ['anyone']))->assertNotFound($case);
    }
});

it('refuses a request that is not a short list of handles', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $scene = seatplanBlockScene($brand);
    $viewer = seatLinksMember($brand);
    $url = '/my/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/profile-links';

    $this->actingAs($viewer)->getJson($url.'?'.http_build_query(['handles' => array_map(fn (int $n): string => 'h'.$n, range(1, 26))]))->assertUnprocessable();
    $this->actingAs($viewer)->getJson($url.'?handles=sam')->assertUnprocessable();
    $this->actingAs($viewer)->getJson($url.'?'.http_build_query(['handles' => [str_repeat('x', 65)]]))->assertUnprocessable();
    // Asking for nothing answers nothing.
    $this->actingAs($viewer)->getJson($url)->assertOk()->assertExactJson(['links' => []]);
    $this->actingAs($viewer)->getJson($url.'?'.http_build_query(['handles' => array_map(fn (int $n): string => 'h'.$n, range(1, 25))]))->assertOk();
});

it('says what it is: private to the viewer, never stored, and no identity in the body', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $public = seatLinksPerson($brand, 'public-pia', 'public');
    $scene = seatLinksScene($brand, [$public]);

    $response = $this->actingAs(seatLinksMember($brand))->getJson(seatLinksUrl($scene, ['public-pia']))->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');

    foreach ([$public['id'], 'Real Public-pia', 'private-mail.example', $scene['eventId'], $scene['plan']->id] as $secret) {
        expect($response->getContent())->not->toContain($secret);
    }
});

it('asks the database the same number of questions for one handle as for twenty-five', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $people = [];

    foreach (range(1, 25) as $n) {
        $people[] = seatLinksPerson($brand, 'person-'.$n, $n % 2 === 0 ? 'public' : 'internal');
    }

    $scene = seatLinksScene($brand, $people);
    $viewer = seatLinksMember($brand);
    // Warm: the occupancy is a cached string after the first read.
    seatLinksAsk($this, $viewer, $scene, ['person-1']);

    $queries = function (array $handles) use ($viewer, $scene): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        seatLinksAsk($this, $viewer, $scene, $handles);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $one = $queries(['person-1']);
    $all = $queries(array_column($people, 'handle'));

    expect($all)->toBe($one);
});

it('is throttled per account', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $this->activateModule('community', $brand);
    $scene = seatplanBlockScene($brand);
    $viewer = seatLinksMember($brand);
    $other = seatLinksMember($brand);
    $url = '/my/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/profile-links';

    foreach (range(1, 60) as $_) {
        $this->actingAs($viewer)->getJson($url)->assertOk();
    }

    $this->actingAs($viewer)->getJson($url)->assertStatus(429);
    // One account's budget is not another's.
    $this->actingAs($other)->getJson($url)->assertOk();
});
