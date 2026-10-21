<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0065 on the tournament pages (D-CMP-50, #598): a person on a page a
 * visitor or another participant reads is `@username`, never the display
 * name — and the name is not in the page's props at all, because a name in
 * the JSON is the name on the page whether or not a template prints it.
 *
 * The console keeps real names (the desk has to shout one across the hall),
 * and a profile link exists only where Community is active and the viewer may
 * open the profile.
 *
 * `Identity\Models\User` appears here only because `actingAs()` needs a real
 * account row; people reach `ParticipantProfile` the only way they ever do,
 * through Identity's `UserProfileUpdated`. Helper names are process-global
 * (.ai/rules/tests.md), so this file's are prefixed `handlesTest`.
 */

/**
 * A person as Identity announces them: the real name, the handle and the
 * profile visibility Community gates the link on. With `$brand` they are also
 * a member of that brand's community, which `internal` visibility needs of
 * the *viewer*.
 */
function handlesTestPerson(string $userId, string $displayName, string $username, string $visibility = 'internal', ?Brand $brand = null): void
{
    event(new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: $displayName,
        username: $username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: $visibility,
        listedInAttendees: true,
        locale: 'de',
        updatedAt: now()->toIso8601String(),
    ));

    if ($brand !== null) {
        event(new BrandMembershipProfileUpdated(
            userId: $userId,
            brandId: (string) $brand->getKey(),
            avatarUrl: null,
            bannerUrl: null,
            firstSeenAt: now()->subDay()->toIso8601String(),
            updatedAt: now()->toIso8601String(),
        ));
    }
}

/**
 * A drawn two-team competition at a public event. The first team's captain is
 * Anna Beispiel (@anna); the second team's captain has no profile row at all.
 *
 * @return array{0: Competition, 1: list<Entrant>, 2: array<string, string>, 3: string, 4: string}
 *                                                                                                 the competition, its field, entrant => user ULID, the competition page path and the first team's page path
 */
function handlesTestField(Brand $brand): array
{
    $eventId = competitionPublicEvent((string) $brand->getKey());

    [$competition, $field, $members] = competitionFieldWithRosters(2, [
        'event_id' => $eventId,
        'slug' => 'handle-cup',
    ]);

    competitionGeneratedStage($competition);

    $page = '/events/event-'.strtolower($eventId).'/tournaments/handle-cup';

    return [$competition, $field, $members, $page, $page.'/teams/'.$field[0]->competition_team_id];
}

/**
 * Everything a page handed to the browser except the shared props that carry
 * the signed-in viewer's *own* account (`auth`).
 */
function handlesTestPayload(AssertableInertia $page): string
{
    $props = $page->toArray()['props'];
    unset($props['auth']);

    return json_encode($props, JSON_THROW_ON_ERROR);
}

it('prints handles on the competition page and keeps the real names out of its props', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    [$competition, $field, $members, $path] = handlesTestField($brand);
    handlesTestPerson($members[$field[0]->id], 'Anna Beispiel', 'anna');

    $looking = competitionEligibleUser($competition->event_id, (string) $brand->getKey());
    handlesTestPerson($looking, 'Bernd Suchend', 'bernd');
    app(ExpressInterest::class)->handle($competition, $looking, 'Spiele Support');

    $this->get($path)
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($members, $field, $looking): void {
            $page
                ->where('page.teams.0.members', [['username' => 'anna', 'profileUrl' => null]])
                // The second captain never had a profile projected: a
                // placeholder on the page, no name and no id behind it.
                ->where('page.teams.1.members', [['username' => null, 'profileUrl' => null]])
                ->where('page.interested', [['username' => 'bernd', 'profileUrl' => null, 'note' => 'Spiele Support']]);

            $json = handlesTestPayload($page);

            expect($json)
                ->not->toContain('Anna Beispiel')
                ->not->toContain('Bernd Suchend')
                ->not->toContain('@example.test')
                ->not->toContain($members[$field[0]->id])
                ->not->toContain($members[$field[1]->id])
                ->not->toContain($looking);
        });
});

it('prints handles on the team page and keeps the real names out of its props', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    [, $field, $members, , $teamPath] = handlesTestField($brand);
    handlesTestPerson($members[$field[0]->id], 'Anna Beispiel', 'anna');

    $this->get($teamPath)
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($members, $field): void {
            $page->where('page.members', [['username' => 'anna', 'profileUrl' => null]]);

            expect(handlesTestPayload($page))
                ->not->toContain('Anna Beispiel')
                ->not->toContain('@example.test')
                ->not->toContain($members[$field[0]->id]);
        });
});

it('prints an erased person as a placeholder, never by name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    [, $field, $members, $path, $teamPath] = handlesTestField($brand);
    $erased = $members[$field[0]->id];
    handlesTestPerson($erased, 'Erik Erased', 'erik');
    event(new UserAnonymized($erased, now()->toIso8601String()));

    $this->get($path)
        ->assertInertia(function (AssertableInertia $page) use ($erased): void {
            $page->where('page.teams.0.members', [['username' => null, 'profileUrl' => null]]);

            expect(handlesTestPayload($page))->not->toContain('Erik')->not->toContain($erased);
        });

    $this->app->forgetScopedInstances();

    $this->get($teamPath)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.members', [['username' => null, 'profileUrl' => null]]));
});

it('links a handle to the profile only where Community is active and the viewer may open it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    [$competition, $field, $members, $path, $teamPath] = handlesTestField($brand);
    $anna = $members[$field[0]->id];
    $bea = $members[$field[1]->id];
    $looking = competitionEligibleUser($competition->event_id, (string) $brand->getKey());

    $people = static function () use ($brand, $anna, $bea, $looking): void {
        handlesTestPerson($anna, 'Anna Beispiel', 'anna', 'public', $brand);
        handlesTestPerson($bea, 'Bea Brandmitglied', 'bea', 'internal', $brand);
        handlesTestPerson($looking, 'Bernd Suchend', 'bernd', 'public', $brand);
    };

    $people();
    app(ExpressInterest::class)->handle($competition, $looking, null);

    // Community is not active for the brand: a handle, and no link at all
    // (ADR-0065 point 2) — the profile page does not exist there, whatever the
    // profile's visibility says.
    $this->get($path)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.teams.0.members.0', ['username' => 'anna', 'profileUrl' => null])
            ->where('page.interested.0.profileUrl', null));

    // Community's projections listen only while it is active, so the people
    // announce themselves again once it is.
    $this->activateModule('community', $brand);
    $people();
    $this->app->forgetScopedInstances();

    // A guest: the public profiles link, the brand-internal one does not (a
    // link that would 404 is not printed).
    $this->get($path)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.teams.0.members.0', ['username' => 'anna', 'profileUrl' => '/u/anna'])
            ->where('page.teams.1.members.0', ['username' => 'bea', 'profileUrl' => null])
            ->where('page.interested.0', ['username' => 'bernd', 'profileUrl' => '/u/bernd', 'note' => null]));

    $this->app->forgetScopedInstances();

    $this->get($teamPath)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.members.0.profileUrl', '/u/anna'));

    // A member of the brand's community may open the internal profile too,
    // and the shared public part is re-linked for them.
    $viewer = User::factory()->create();
    handlesTestPerson((string) $viewer->getKey(), 'Vera Viewer', 'vera', 'internal', $brand);
    $this->app->forgetScopedInstances();

    $this->actingAs($viewer)
        ->get($path)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.teams.0.members.0.profileUrl', '/u/anna')
            ->where('page.teams.1.members.0.profileUrl', '/u/bea')
            ->where('page.interested.0.profileUrl', '/u/bernd'));
});

it('shows the teammates of /my/tournaments as handles, without names, e-mail or ids', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent((string) $brand->getKey());

    $captain = User::factory()->create();
    $mate = User::factory()->create();
    $unprojected = User::factory()->create();

    foreach ([$captain, $mate, $unprojected] as $user) {
        competitionEligibleUser($eventId, (string) $brand->getKey(), (string) $user->getKey());
    }

    $people = static function () use ($brand, $captain, $mate): void {
        handlesTestPerson((string) $captain->getKey(), 'Kapitän Klarname', 'kapitaen', 'public', $brand);
        handlesTestPerson((string) $mate->getKey(), 'Mia Mitspielerin', 'mia', 'public', $brand);
    };

    $people();

    $team = app(CreateTeam::class)->handle((string) $brand->getKey(), $eventId, 'Kellerkinder', (string) $captain->getKey());
    app(JoinTeamByCode::class)->handle((string) $brand->getKey(), $team->invite_code, (string) $mate->getKey());
    app(JoinTeamByCode::class)->handle((string) $brand->getKey(), $team->refresh()->invite_code, (string) $unprojected->getKey());

    $this->actingAs($captain)
        ->get('/my/tournaments')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($mate, $unprojected): void {
            $page->where('teams.0.members', [
                ['username' => 'kapitaen', 'profileUrl' => null, 'isYou' => true],
                ['username' => 'mia', 'profileUrl' => null, 'isYou' => false],
                ['username' => null, 'profileUrl' => null, 'isYou' => false],
            ]);

            expect(handlesTestPayload($page))
                ->not->toContain('Kapitän Klarname')
                ->not->toContain('Mia Mitspielerin')
                ->not->toContain('@example.test')
                ->not->toContain((string) $mate->getKey())
                ->not->toContain((string) $unprojected->getKey());
        });

    $this->activateModule('community', $brand);
    $people();
    $this->app->forgetScopedInstances();

    $this->actingAs($captain)
        ->get('/my/tournaments')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('teams.0.members.1', ['username' => 'mia', 'profileUrl' => '/u/mia', 'isYou' => false]));
});

it('tells a captain who is still outside by handle, and the desk by name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent((string) $brand->getKey());

    $discipline = Discipline::factory()->teamSize(2)->create();
    $competition = Competition::factory()->create([
        'discipline_id' => $discipline->getKey(),
        'event_id' => $eventId,
        'check_in_mode' => CheckInMode::SelfService,
        'requires_event_check_in' => true,
        'check_in_opens_minutes_before' => 180,
        'starts_at' => now()->addHours(2),
    ]);

    $captain = User::factory()->create();
    $mate = User::factory()->create();
    competitionEligibleUser($eventId, (string) $brand->getKey(), (string) $captain->getKey());
    competitionEligibleUser($eventId, (string) $brand->getKey(), (string) $mate->getKey());
    handlesTestPerson((string) $captain->getKey(), 'Kapitän Klarname', 'kapitaen');
    handlesTestPerson((string) $mate->getKey(), 'Mia Mitspielerin', 'mia');

    $team = app(CreateTeam::class)->handle((string) $brand->getKey(), $eventId, 'Halb da', (string) $captain->getKey());
    app(JoinTeamByCode::class)->handle((string) $brand->getKey(), $team->invite_code, (string) $mate->getKey());
    $entrant = app(EnterCompetition::class)->handle($competition, $team->refresh());

    // Only the captain has been through the door.
    $admissionId = (string) Str::ulid();
    $registrationId = (string) Str::ulid();
    event(new AdmissionIssued(
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        role: 'attendee',
        holderUserId: (string) $captain->getKey(),
        issuedAt: now()->toIso8601String(),
        buyerUserId: (string) $captain->getKey(),
    ));
    event(new AdmissionCheckedIn(
        checkInId: (string) Str::ulid(),
        admissionId: $admissionId,
        registrationId: $registrationId,
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
    ));

    $this->actingAs($captain)
        ->post('/my/tournaments/entries/'.$entrant->getKey().'/check-in')
        ->assertSessionHasErrors('entrant');

    $sentence = session('errors')->first('entrant');

    expect($sentence)->toContain('@mia')->not->toContain('Mia Mitspielerin');

    // The desk's sentence is the console's and names the person.
    $desk = null;

    try {
        app(CheckInEntrant::class)->handle($entrant->refresh());
    } catch (CompetitionEntryException $e) {
        $desk = $e->getMessage();
    }

    expect($desk)->toContain('Mia Mitspielerin')->not->toContain('@mia');
});

it('keeps the real names in the console', function (): void {
    // Rows first: the admin host resolves no brand (.ai/rules/tests.md).
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    [$competition, $field, $members] = handlesTestField($brand);
    handlesTestPerson($members[$field[0]->id], 'Anna Beispiel', 'anna');

    $looking = competitionEligibleUser($competition->event_id, (string) $brand->getKey());
    handlesTestPerson($looking, 'Bernd Suchend', 'bernd');
    app(ExpressInterest::class)->handle($competition, $looking, 'Spiele Support');

    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/entrants')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entrants.0.members.0.displayName', 'Anna Beispiel')
            ->where('interested.0.displayName', 'Bernd Suchend'));
});
