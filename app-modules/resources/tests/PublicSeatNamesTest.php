<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Event\Events\EventSeatNamesPolicyChanged;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Users\ProfileLinks;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatPerson;

/**
 * Names on the public seat plan (D-RES-08, ADR-0089). A place carries a name
 * only when the event switched names on **and** the person who holds it opted
 * in; what is printed is the handle, never the real name. The names ride in
 * the cached occupancy answer, so every change of either consent has to drop
 * that answer at once — these tests move the clock by nothing, which proves a
 * bump and not a TTL.
 *
 * Helpers prefixed `seatNames` (process-global, `.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();
});

/**
 * A person who may be named: a real account with a real name and address (so
 * a leak would show), told to Resources the way Identity tells it.
 *
 * @return array{user: User, id: string, handle: string}
 */
function seatNamesPerson(string $handle, bool $shares = true, string $name = 'Berta Beispiel'): array
{
    $user = User::factory()->create([
        'name' => $name,
        'email' => Str::lower(Str::before($name, ' ')).'.'.$handle.'@private-mail.example',
        'username' => $handle,
        'show_seat_publicly' => $shares,
    ]);

    seatNamesProfile($user, $shares);

    return ['user' => $user, 'id' => (string) $user->getKey(), 'handle' => $handle];
}

function seatNamesProfile(User $user, bool $shares, ?string $handle = null): void
{
    event(new UserProfileUpdated(
        userId: (string) $user->getKey(),
        email: $user->email,
        displayName: $user->name,
        username: $handle ?? $user->username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: false,
        locale: null,
        updatedAt: now()->toIso8601String(),
        showSeatPublicly: $shares,
    ));
}

function seatNamesEventSwitch(array $scene, Brand $brand, bool $on): void
{
    event(new EventSeatNamesPolicyChanged(eventId: $scene['eventId'], brandId: $brand->getKey(), seatNamesPublic: $on));
}

/**
 * Seats a person on a place of the scene: a placed claim of theirs and a
 * confirmed booking of it — the organizer's plan names this person too.
 */
function seatNamesSit(array $scene, Brand $brand, int $index, string $userId, BookingState $state = BookingState::Confirmed): ResourceBooking
{
    $claim = seatingClaim($scene['eventId'], (string) Str::ulid(), $userId, [$scene['type']->id]);

    return seatingBooking($scene['places'][$index], seatingWindow($scene['eventId'], $brand->getKey()), (string) $claim->registration_id, $claim, $state);
}

/**
 * Seats a ticket on a place: the booking is bound to an admission whose
 * holder is `$holderId` (null for a ticket nobody holds yet), bought by the
 * claim's registrant.
 */
function seatNamesSitTicket(array $scene, Brand $brand, int $index, string $registrantId, ?string $holderId): ResourceBooking
{
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $registrationId, $registrantId, [$scene['type']->id]);
    $admission = seatingAdmission($registrationId, $scene['eventId'], holderUserId: $holderId, buyerUserId: $registrantId);
    $booking = seatingBooking($scene['places'][$index], seatingWindow($scene['eventId'], $brand->getKey()), $registrationId, $claim);
    $booking->forceFill(['admission_id' => $admission->getKey()])->save();

    return $booking;
}

/**
 * @param  array{eventId: string, plan: Plan}  $scene
 */
function seatNamesUrl(array $scene): string
{
    return '/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id;
}

/**
 * @return array<string, mixed>
 */
function seatNamesOccupancy(object $test, array $scene): array
{
    return $test->getJson(seatNamesUrl($scene).'/occupancy')->assertOk()->json();
}

it('names nobody while both switches are off, and says so', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    $berta = seatNamesPerson('berta', shares: false);
    seatNamesSit($scene, $brand, 0, $berta['id']);

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['namesEnabled'])->toBeFalse()
        ->and($answer['names'])->toBe([])
        ->and($answer['places'][$scene['places'][0]->getKey()])->toBe('occupied');
});

it('names nobody at an event that switched names on when the person did not opt in', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    seatNamesEventSwitch($scene, $brand, true);
    $quiet = seatNamesPerson('quiet', shares: false);
    $never = User::factory()->create(['username' => 'never']);
    seatNamesSit($scene, $brand, 0, $quiet['id']);
    seatNamesSit($scene, $brand, 1, (string) $never->getKey());

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['namesEnabled'])->toBeTrue()
        ->and($answer['names'])->toBe([])
        ->and($answer['places'][$scene['places'][0]->getKey()])->toBe('occupied')
        ->and($answer['places'][$scene['places'][1]->getKey()])->toBe('occupied');
});

it('names nobody who opted in at an event that did not switch names on', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['namesEnabled'])->toBeFalse()
        ->and($answer['names'])->toBe([]);
});

it('prints the handle of a person who opted in, at an event that switched names on, on their place only', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    $quiet = seatNamesPerson('quiet', shares: false, name: 'Quentin Quiet');
    seatNamesSit($scene, $brand, 0, $berta['id']);
    seatNamesSit($scene, $brand, 1, $quiet['id']);

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['namesEnabled'])->toBeTrue()
        ->and($answer['names'])->toBe([$scene['places'][0]->getKey() => ['username' => 'berta', 'profileUrl' => null]])
        ->and($answer['places'][$scene['places'][1]->getKey()])->toBe('occupied')
        ->and($answer['places'][$scene['places'][2]->getKey()])->toBe('free');
});

it('names the person once for each place they hold', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);
    seatNamesSit($scene, $brand, 2, $berta['id']);

    $names = seatNamesOccupancy($this, $scene)['names'];

    expect(array_keys($names))->toEqualCanonicalizing([$scene['places'][0]->getKey(), $scene['places'][2]->getKey()]);
});

it('prints nothing for a person with no handle, never a placeholder', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    seatNamesEventSwitch($scene, $brand, true);
    $noHandle = (string) Str::ulid();
    $blankHandle = (string) Str::ulid();
    $unlisted = (string) Str::ulid();
    // An opt-in whose handle is gone, one that is blank, and a person nobody told us about.
    SeatPerson::query()->create(['user_id' => $noHandle, 'username' => null, 'shows_seat_publicly' => true]);
    SeatPerson::query()->create(['user_id' => $blankHandle, 'username' => '  ', 'shows_seat_publicly' => true]);
    seatNamesSit($scene, $brand, 0, $noHandle);
    seatNamesSit($scene, $brand, 1, $blankHandle);
    seatNamesSit($scene, $brand, 2, $unlisted);

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['names'])->toBe([])
        ->and(collect($answer['places'])->values()->unique()->all())->toBe(['occupied']);
});

it('names the ticket holder, not the buyer, and the buyer only while no one holds the ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 4);
    seatNamesEventSwitch($scene, $brand, true);
    $buyer = seatNamesPerson('buyer', name: 'Bernd Käufer');
    $friend = seatNamesPerson('friend', name: 'Frieda Freundin');
    $shy = seatNamesPerson('shy', shares: false, name: 'Sven Scheu');
    seatNamesSitTicket($scene, $brand, 0, $buyer['id'], $friend['id']);
    seatNamesSitTicket($scene, $brand, 1, $buyer['id'], null);
    // A ticket handed to somebody who did not opt in: the buyer's consent is not theirs.
    seatNamesSitTicket($scene, $brand, 2, $buyer['id'], $shy['id']);

    $names = seatNamesOccupancy($this, $scene)['names'];

    expect($names)->toBe([
        $scene['places'][0]->getKey() => ['username' => 'friend', 'profileUrl' => null],
        $scene['places'][1]->getKey() => ['username' => 'buyer', 'profileUrl' => null],
    ]);
});

it('names a place once its booking is firm and not while it is a hold', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    $held = seatNamesSit($scene, $brand, 0, $berta['id'], BookingState::Held);
    seatNamesSit($scene, $brand, 1, $berta['id']);

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['places'][$scene['places'][0]->getKey()])->toBe('occupied')
        ->and(array_keys($answer['names']))->toBe([$scene['places'][1]->getKey()]);

    $held->forceFill(['state' => BookingState::Released])->save();
});

it('never names an orga reservation', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    $booking = seatingBooking($scene['places'][0], seatingWindow($scene['eventId'], $brand->getKey()), (string) Str::ulid());
    $booking->forceFill(['holder_type' => ResourceBooking::HOLDER_OPERATOR, 'holder_id' => $berta['id'], 'registration_id' => null, 'label' => 'Reserved for berta'])->save();

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['places'][$scene['places'][0]->getKey()])->toBe('occupied')
        ->and($answer['names'])->toBe([])
        ->and(json_encode($answer))->not->toContain('Reserved');
});

it('puts a profile link on the handle only where Community is on and a guest may open the profile', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    seatNamesEventSwitch($scene, $brand, true);
    $open = seatNamesPerson('open');
    $closed = seatNamesPerson('closed');
    seatNamesSit($scene, $brand, 0, $open['id']);
    seatNamesSit($scene, $brand, 1, $closed['id']);

    // A stand-in for Community's verdict, which records whom it was asked for.
    $asked = [];
    $this->app->instance(ProfileLinks::class, new class($asked, $open['id']) implements ProfileLinks
    {
        /** @param  array<int, mixed>  $asked */
        public function __construct(private array &$asked, private readonly string $openId) {}

        public function openable(array $userIds, ?Authenticatable $viewer): array
        {
            $this->asked[] = $viewer;

            return array_values(array_intersect($userIds, [$this->openId]));
        }
    });

    // Community off for the brand: plain handles, and Community is not asked.
    $off = seatNamesOccupancy($this, $scene)['names'];
    expect($off[$scene['places'][0]->getKey()]['profileUrl'])->toBeNull()
        ->and($asked)->toBe([]);

    $this->activateModule('community', $brand);
    app(BrandCache::class)->bumpScope($brand->getKey(), 'seating:'.$scene['eventId']);

    $on = seatNamesOccupancy($this, $scene)['names'];

    expect($on[$scene['places'][0]->getKey()])->toBe(['username' => 'open', 'profileUrl' => '/u/open'])
        ->and($on[$scene['places'][1]->getKey()])->toBe(['username' => 'closed', 'profileUrl' => null])
        // The answer is shared by everybody, so Community is asked for a visitor with no account.
        ->and($asked)->toBe([null]);
});

it('has a person\'s choice take effect on the next read, in both directions', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta', shares: false);
    seatNamesSit($scene, $brand, 0, $berta['id']);
    $place = $scene['places'][0]->getKey();

    // Warm: nobody is named.
    $first = $this->getJson(seatNamesUrl($scene).'/occupancy')->assertOk();
    expect($first->json('names'))->toBe([]);

    // Opting in drops the cached answer: no waiting for the three seconds.
    seatNamesProfile($berta['user'], true);
    $named = $this->getJson(seatNamesUrl($scene).'/occupancy')->assertOk();

    expect($named->json('names.'.$place.'.username'))->toBe('berta')
        ->and($named->headers->get('ETag'))->not->toBe($first->headers->get('ETag'));

    // Withdrawing drops it again; the handle is in no body from here on.
    seatNamesProfile($berta['user'], false);
    $gone = $this->getJson(seatNamesUrl($scene).'/occupancy')->assertOk();

    expect($gone->json('names'))->toBe([])
        ->and($gone->getContent())->not->toContain('berta');
});

it('has a renamed handle replace the old one on the next read', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);

    expect($this->getJson(seatNamesUrl($scene).'/occupancy')->json('names.'.$scene['places'][0]->getKey().'.username'))->toBe('berta');

    seatNamesProfile($berta['user'], true, handle: 'bertha');
    $renamed = $this->getJson(seatNamesUrl($scene).'/occupancy');

    expect($renamed->json('names.'.$scene['places'][0]->getKey().'.username'))->toBe('bertha')
        ->and($renamed->getContent())->not->toContain('"berta"');
});

it('has the event\'s switch take effect on the next read, in both directions', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);
    $url = seatNamesUrl($scene).'/occupancy';

    expect($this->getJson($url)->json('namesEnabled'))->toBeFalse();

    seatNamesEventSwitch($scene, $brand, true);
    $on = $this->getJson($url);

    expect($on->json('namesEnabled'))->toBeTrue()
        ->and($on->json('names.'.$scene['places'][0]->getKey().'.username'))->toBe('berta');

    seatNamesEventSwitch($scene, $brand, false);
    $off = $this->getJson($url);

    expect($off->json('namesEnabled'))->toBeFalse()
        ->and($off->json('names'))->toBe([])
        ->and($off->getContent())->not->toContain('berta');
});

it('leaves the cache alone for a profile save that changes nothing the plan would print', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    $stranger = User::factory()->create(['username' => 'stranger']);
    seatNamesSit($scene, $brand, 0, $berta['id']);
    $scope = 'seating:'.$scene['eventId'];
    $version = fn (): int => app(BrandCache::class)->scopeVersion($brand->getKey(), $scope);
    $before = $version();

    // The same consent and handle again, and somebody who never opted in and holds no place: their row (#817)
    // keeps the handle for an attendees' view and touches no event's cache.
    seatNamesProfile($berta['user'], true);
    seatNamesProfile($stranger, false);

    expect($version())->toBe($before)
        ->and(SeatPerson::query()->whereKey((string) $stranger->getKey())->value('shows_seat_publicly'))->toBeFalse();

    seatNamesProfile($berta['user'], false);

    expect($version())->toBeGreaterThan($before);
});

it('drops a person\'s name the moment they are erased, however the erasure arrives', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    seatNamesEventSwitch($scene, $brand, true);
    $byHandler = seatNamesPerson('handler');
    $byEvent = seatNamesPerson('eventful');
    seatNamesSit($scene, $brand, 0, $byHandler['id']);
    seatNamesSit($scene, $brand, 1, $byEvent['id']);

    expect(seatNamesOccupancy($this, $scene)['names'])->toHaveCount(2);

    // Resources' own GDPR handler.
    (new ResourcesGdprHandler)->delete(SubjectRef::forUser($byHandler['id']), DeletionMode::Anonymize);

    $afterHandler = $this->getJson(seatNamesUrl($scene).'/occupancy');
    expect($afterHandler->json('names'))->toHaveCount(1)
        ->and($afterHandler->getContent())->not->toContain('handler');

    // Identity's announcement alone, the claim and ticket pointers still in place.
    event(new UserAnonymized(userId: $byEvent['id'], anonymizedAt: now()->toIso8601String()));

    $afterEvent = $this->getJson(seatNamesUrl($scene).'/occupancy');
    expect($afterEvent->json('names'))->toBe([])
        ->and($afterEvent->getContent())->not->toContain('eventful');

    foreach ([$byHandler, $byEvent] as $erased) {
        $row = SeatPerson::query()->findOrFail($erased['id']);

        expect($row->username)->toBeNull()
            ->and($row->shows_seat_publicly)->toBeFalse()
            ->and($row->anonymized_at)->not->toBeNull();
    }
});

it('does not give a name back when a profile event arrives after the erasure', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);

    event(new UserAnonymized(userId: $berta['id'], anonymizedAt: now()->toIso8601String()));

    // An event already in flight, and a replay: both still say "shows".
    seatNamesProfile($berta['user'], true);
    $this->artisan('identity:replay-profiles')->assertSuccessful();

    expect(seatNamesOccupancy($this, $scene)['names'])->toBe([])
        ->and(SeatPerson::query()->findOrFail($berta['id'])->shows_seat_publicly)->toBeFalse();
});

it('tombstones the merged-away account and lets the surviving account\'s consent decide', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $closed = seatNamesPerson('closed');
    $survivor = seatNamesPerson('survivor', shares: false);
    seatNamesSit($scene, $brand, 0, $closed['id']);

    expect(seatNamesOccupancy($this, $scene)['names'])->toHaveCount(1);

    identityMergeDispatch($survivor['id'], $closed['id']);

    $answer = seatNamesOccupancy($this, $scene);

    expect($answer['names'])->toBe([])
        ->and(SeatPerson::query()->findOrFail($closed['id'])->anonymized_at)->not->toBeNull();

    seatNamesProfile($survivor['user'], true);

    expect(seatNamesOccupancy($this, $scene)['names'][$scene['places'][0]->getKey()]['username'])->toBe('survivor');
});

it('keeps another brand\'s names to that brand, whatever the person agreed to elsewhere', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);

    $other = Brand::factory()->withDomain('other-brand.test')->create();
    $this->activateModule('resources', $other);

    // The other brand's host cannot read this brand's plan, names or no names.
    $this->getJson('http://other-brand.test'.seatNamesUrl($scene).'/occupancy')->assertNotFound();
    $this->getJson('http://other-brand.test'.seatNamesUrl($scene))->assertNotFound();

    // And at the other brand's own event, where the organizer said nothing, the same person is not named.
    $this->withBrand($other);
    $otherScene = seatplanBlockScene($other, places: 1);
    seatNamesSit($otherScene, $other, 0, $berta['id']);

    $answer = $this->getJson('http://other-brand.test'.seatNamesUrl($otherScene).'/occupancy')->assertOk()->json();

    expect($answer['namesEnabled'])->toBeFalse()
        ->and($answer['names'])->toBe([])
        ->and($answer['places'][$otherScene['places'][0]->getKey()])->toBe('occupied');

    // Switching it on there is that event's organizer's call and names her there.
    seatNamesEventSwitch($otherScene, $other, true);

    expect($this->getJson('http://other-brand.test'.seatNamesUrl($otherScene).'/occupancy')->json('names'))->toHaveCount(1);

    // The first brand's event is unaffected by all of it.
    expect(ResourceEventWindow::withoutBrandScope()->where('event_id', $scene['eventId'])->value('seat_names_public'))->toBeTrue();
});

it('carries no real name, e-mail or id of anybody in the public answers or the block\'s props', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta', name: 'Berta Beispielfrau');
    $buyer = seatNamesPerson('buyer', name: 'Bernd Kaeufer');
    $first = seatNamesSit($scene, $brand, 0, $berta['id']);
    $ticket = seatNamesSitTicket($scene, $brand, 1, $buyer['id'], $berta['id']);

    StaticPage::factory()->published()->create([
        'slug' => 'hall',
        'blocks' => [['type' => 'public-seatplan', 'data' => seatplanBlockData($scene['eventId'], $scene['plan']->id)]],
    ]);

    $bodies = [
        'plan' => $this->getJson(seatNamesUrl($scene))->assertOk()->getContent(),
        'occupancy' => $this->getJson(seatNamesUrl($scene).'/occupancy')->assertOk()->getContent(),
        'page' => $this->get('/pages/hall')->assertOk()->getContent(),
    ];

    $private = [
        'Berta Beispielfrau', 'Bernd Kaeufer', 'Beispielfrau', $berta['user']->email, $buyer['user']->email,
        $berta['id'], $buyer['id'], $first->registration_id, $first->claim_id, $ticket->admission_id, $ticket->registration_id,
    ];

    foreach ($bodies as $which => $body) {
        foreach ($private as $secret) {
            expect($body)->not->toContain((string) $secret, $which.' leaks '.$secret);
        }
    }

    // The handle is the one thing of her it says, and only in the occupancy.
    expect($bodies['occupancy'])->toContain('"username":"berta"')
        ->and($bodies['plan'])->not->toContain('berta')
        ->and($bodies['page'])->not->toContain('berta');
});

it('serves the names in a cacheable answer that is the same for everybody', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesEventSwitch($scene, $brand, true);
    $berta = seatNamesPerson('berta');
    seatNamesSit($scene, $brand, 0, $berta['id']);
    $url = seatNamesUrl($scene).'/occupancy';

    $guest = $this->getJson($url)->assertOk();
    $this->actingAs(User::factory()->create());
    $member = $this->getJson($url)->assertOk();

    expect($member->getContent())->toBe($guest->getContent())
        ->and($guest->headers->get('Cache-Control'))->toContain('public')
        ->and($guest->headers->getCookies())->toBe([]);
});

it('keeps the window\'s switch off for an event that was never told, and ignores an unknown event', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);

    expect(ResourceEventWindow::forEvent($brand->getKey(), $scene['eventId'])->seat_names_public)->toBeFalse();

    // An event Resources has no window for: nothing to update, nothing to break.
    event(new EventSeatNamesPolicyChanged(eventId: (string) Str::ulid(), brandId: $brand->getKey(), seatNamesPublic: true));

    seatNamesEventSwitch($scene, $brand, true);
    expect(ResourceEventWindow::forEvent($brand->getKey(), $scene['eventId'])->seat_names_public)->toBeTrue();
});

it('exports what the seat plan may print of the person, and nobody else\'s', function (): void {
    $this->withBrand();
    $berta = seatNamesPerson('berta');
    seatNamesPerson('other');

    $export = (new ResourcesGdprHandler)->exportFor(SubjectRef::forUser($berta['id']));

    expect($export['public_seat_name'])->toHaveCount(1)
        ->and($export['public_seat_name'][0]['username'])->toBe('berta')
        ->and($export['public_seat_name'][0]['shown_on_public_seat_plans'])->toBeTrue();
});

/*
 * #817 (ADR-0089, amendment #817): an event may let its signed-in attendees see the handle on every occupied place, whatever
 * each occupant chose for the public plan. The handles ride on the viewer's own "my seat" answer, for a viewer
 * with a claim or ticket of the event only, and never on a public answer.
 */
function seatNamesSwitches(array $scene, Brand $brand, bool $public, bool $attendees): void
{
    event(new EventSeatNamesPolicyChanged(eventId: $scene['eventId'], brandId: $brand->getKey(), seatNamesPublic: $public, seatNamesAttendees: $attendees));
}

/**
 * @return array<string, mixed>
 */
function seatNamesMine(object $test, array $scene, User $viewer): array
{
    return $test->actingAs($viewer)->getJson('/my/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id)->assertOk()->json();
}

it('shows a signed-in attendee every occupied place\'s handle, whatever the occupant chose for the public plan', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    seatNamesSwitches($scene, $brand, public: false, attendees: true);
    $berta = seatNamesPerson('berta', shares: false);
    $carl = seatNamesPerson('carl', shares: true, name: 'Carl Clausen');
    seatNamesSit($scene, $brand, 0, $berta['id']);
    seatNamesSit($scene, $brand, 1, $carl['id']);
    [$bertaPlace, $carlPlace] = [(string) $scene['places'][0]->getKey(), (string) $scene['places'][1]->getKey()];

    $mine = seatNamesMine($this, $scene, $carl['user']);

    expect($mine['attendeeNames'][$bertaPlace]['username'])->toBe('berta')
        ->and($mine['attendeeNames'][$carlPlace]['username'])->toBe('carl')
        ->and(json_encode($mine))->not->toContain('Berta Beispiel')
        ->and(json_encode($mine))->not->toContain('private-mail')
        // The public answer still asks the public switch and each person's own consent.
        ->and(seatNamesOccupancy($this, $scene)['names'])->toBe([]);

    seatNamesSwitches($scene, $brand, public: true, attendees: true);

    expect(array_column(seatNamesOccupancy($this, $scene)['names'], 'username'))->toBe(['carl']);
});

it('gives the attendees\' handles to nobody without a seat at the event, and to nobody while the event says no', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    seatNamesSwitches($scene, $brand, public: false, attendees: true);
    $berta = seatNamesPerson('berta', shares: false);
    $carl = seatNamesPerson('carl', shares: false, name: 'Carl Clausen');
    seatNamesSit($scene, $brand, 0, $berta['id']);
    seatNamesSit($scene, $brand, 1, $carl['id']);
    $stranger = User::factory()->create();

    expect(seatNamesMine($this, $scene, $stranger)['attendeeNames'])->toBe([])
        ->and(seatNamesMine($this, $scene, $carl['user'])['attendeeNames'])->toHaveCount(2);

    // Off again: the next read, not the TTL.
    seatNamesSwitches($scene, $brand, public: false, attendees: false);

    expect(seatNamesMine($this, $scene, $carl['user'])['attendeeNames'])->toBe([]);
});

it('has a renamed handle of somebody who never opted in replace the old one in the attendees\' view on the next read', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    seatNamesSwitches($scene, $brand, public: false, attendees: true);
    $berta = seatNamesPerson('berta', shares: false);
    seatNamesSit($scene, $brand, 0, $berta['id']);
    $place = (string) $scene['places'][0]->getKey();

    expect(seatNamesMine($this, $scene, $berta['user'])['attendeeNames'][$place]['username'])->toBe('berta');

    seatNamesProfile($berta['user'], false, 'berta2');

    expect(seatNamesMine($this, $scene, $berta['user'])['attendeeNames'][$place]['username'])->toBe('berta2');
});
