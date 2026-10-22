<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Blocks\CompetitionBlockReader;
use Konventix\Competition\Blocks\CompetitionParticipantsBlock;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Gdpr\ForgetPerson;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Platform\Models\Brand;

/**
 * The participant list block (D-CMP-46): who is in, and nothing more than the
 * competition's public page shows. The handle (ADR-0065) is the only thing
 * that names a player; the real name, the e-mail, the account's ULID and the
 * team's invite code never reach the props, whether or not a template would
 * print them. The people are worked out by `Support\ParticipantHandles` and
 * carried as `RosterMemberData`, the same as the competition and team pages
 * (D-CMP-50), so this file asserts that shape and not a second one.
 */

/**
 * A person as Identity announces them, with a profile visibility Community
 * gates the link on (the shared `competitionParticipantName()` announces
 * `internal` and no brand membership) and, with `$brand`, as a member of that
 * brand's community. Prefixed: helper names are process-global
 * (.ai/rules/tests.md).
 */
function cmpParticipantsAnnounce(string $userId, string $displayName, string $username, string $visibility, Brand $brand): void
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

    event(new BrandMembershipProfileUpdated(
        userId: $userId,
        brandId: (string) $brand->getKey(),
        avatarUrl: null,
        bannerUrl: null,
        firstSeenAt: now()->subDay()->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    ));
}

/**
 * A team with the given players on its roster (oldest first) and an entry in
 * the competition. A player is `[handle, display name]`; an account with no
 * profile row at all is `null`. Returns the entrant and, by player, the
 * account ULIDs.
 *
 * @param  list<array{0: string, 1: string}|null>  $players
 * @return array{0: Entrant, 1: list<string>}
 */
function cmpParticipantsTeam(Competition $competition, string $name, array $players, EntrantState $state = EntrantState::Registered, ?int $seed = null): array
{
    $team = CompetitionTeam::factory()->forEvent($competition->event_id)->create(['name' => $name]);
    $userIds = [];

    foreach ($players as $index => $player) {
        $userId = (string) Str::ulid();
        $userIds[] = $userId;

        if ($player !== null) {
            competitionParticipantName($userId, $player[1], $player[0]);
        }

        $member = new CompetitionTeamMember([
            'competition_team_id' => $team->getKey(),
            'user_id' => $userId,
            'role' => $index === 0 ? TeamRole::Captain : TeamRole::Member,
        ]);
        $member->forceFill(['brand_id' => $team->brand_id, 'created_at' => now()->addSeconds($index)])->save();
    }

    $entrant = Entrant::factory()->create([
        'competition_id' => $competition->getKey(),
        'competition_team_id' => $team->getKey(),
        'state' => $state,
        'seed' => $seed,
    ]);

    return [$entrant, $userIds];
}

/**
 * @return array{0: Brand, 1: Competition}
 */
function cmpParticipantsCompetition(Brand $brand): array
{
    $eventId = competitionListedEvent($brand->getKey());

    return [$brand, Competition::factory()->forEvent($eventId)->create(['name' => 'Main Cup', 'slug' => 'main-cup', 'max_entrants' => 16])];
}

it('lists the teams holding a slot with their players as handles, and nothing a person would not publish', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    [$entrant, $ids] = cmpParticipantsTeam($competition, 'Rocket Rascals', [['zaphod', 'Zaphod Beeblebrox'], ['trillian', 'Tricia McMillan']]);
    $team = CompetitionTeam::query()->whereKey($entrant->competition_team_id)->firstOrFail();

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id, 'heading' => null, 'showMembers' => true]);

    expect($props)->toMatchArray([
        'found' => true,
        'heading' => 'Main Cup',
        'competitionName' => 'Main Cup',
        'teamSize' => 1,
        'entrants' => 1,
        'maxEntrants' => 16,
        'showMembers' => true,
        'more' => 0,
    ])
        ->and($props['competitionUrl'])->toBe('/events/event-'.strtolower($competition->event_id).'/tournaments/main-cup')
        ->and($props['teams'])->toBe([[
            'name' => 'Rocket Rascals',
            'incomplete' => false,
            'members' => [
                ['username' => 'zaphod', 'profileUrl' => null],
                ['username' => 'trillian', 'profileUrl' => null],
            ],
        ]]);

    // The whole payload, serialised: the handle is the only name in it.
    $json = json_encode($props, JSON_THROW_ON_ERROR);

    foreach (['Zaphod Beeblebrox', 'Tricia McMillan', 'zaphod@example.test', 'trillian@example.test', $ids[0], $ids[1], $team->invite_code, $team->getKey(), $entrant->getKey()] as $secret) {
        expect($json)->not->toContain($secret);
    }
});

it('lists only the entries the competition\'s page lists: the ones holding a slot', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    cmpParticipantsTeam($competition, 'Registered', [['a1', 'A One']]);
    cmpParticipantsTeam($competition, 'Checked In', [['a2', 'A Two']], EntrantState::CheckedIn);
    cmpParticipantsTeam($competition, 'Half Full', [['a3', 'A Three']], EntrantState::Incomplete);
    cmpParticipantsTeam($competition, 'Gone', [['a4', 'A Four']], EntrantState::Withdrawn);
    cmpParticipantsTeam($competition, 'Thrown Out', [['a5', 'A Five']], EntrantState::Disqualified);

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id]);

    expect(array_column($props['teams'], 'name'))->toBe(['Checked In', 'Half Full', 'Registered'])
        ->and(array_column($props['teams'], 'incomplete'))->toBe([false, true, false])
        ->and($props['entrants'])->toBe(3);
});

it('lists teams by seed and then by name, whoever entered first', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    cmpParticipantsTeam($competition, 'zebras', [['p1', 'P1']]);
    cmpParticipantsTeam($competition, 'Bears', [['p2', 'P2']]);
    cmpParticipantsTeam($competition, 'Walruses', [['p3', 'P3']], seed: 2);
    cmpParticipantsTeam($competition, 'Aardvarks', [['p4', 'P4']]);
    cmpParticipantsTeam($competition, 'Narwhals', [['p5', 'P5']], seed: 1);

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id]);

    expect(array_column($props['teams'], 'name'))->toBe(['Narwhals', 'Walruses', 'Aardvarks', 'Bears', 'zebras']);
});

it('lists team names only when the organizer switches the players off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    cmpParticipantsTeam($competition, 'Rocket Rascals', [['zaphod', 'Zaphod Beeblebrox'], ['trillian', 'Tricia McMillan']]);

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id, 'showMembers' => false]);

    expect($props['showMembers'])->toBeFalse()
        ->and($props['teams'])->toBe([['name' => 'Rocket Rascals', 'incomplete' => false, 'members' => []]])
        ->and(json_encode($props))->not->toContain('zaphod');
});

it('prints no handle for a person who was erased or whose profile never arrived, and never their old name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    [, $ids] = cmpParticipantsTeam($competition, 'Ghosts', [['visible', 'Vera Visible'], ['erased', 'Erika Erased'], null]);
    ForgetPerson::forever($ids[1], now());

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id]);

    expect($props['teams'][0]['members'])->toBe([
        ['username' => 'visible', 'profileUrl' => null],
        ['username' => null, 'profileUrl' => null],
        ['username' => null, 'profileUrl' => null],
    ])->and(json_encode($props))->not->toContain('Erika')->not->toContain('erased');
});

it('links a handle to the profile only where Community is active and a guest may open the profile', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    [, $ids] = cmpParticipantsTeam($competition, 'Linked', [['zaphod', 'Zaphod Beeblebrox'], ['trillian', 'Tricia McMillan']]);
    $block = new CompetitionParticipantsBlock;

    // Community is off for the brand: a handle and no link at all, whatever
    // the profile's visibility says (ADR-0065 point 2).
    cmpParticipantsAnnounce($ids[0], 'Zaphod Beeblebrox', 'zaphod', 'public', $brand);
    cmpParticipantsAnnounce($ids[1], 'Tricia McMillan', 'trillian', 'internal', $brand);

    expect($block->resolve(['competitionId' => $competition->id])['teams'][0]['members'])->toBe([
        ['username' => 'zaphod', 'profileUrl' => null],
        ['username' => 'trillian', 'profileUrl' => null],
    ]);

    // Community's projections listen only while it is active, so the people
    // announce themselves again once it is. The rendering is shared by every
    // visitor, so it carries the guest's links: the public profile links, the
    // brand-internal one — a link that would 404 for a guest — does not.
    $this->activateModule('community', $brand);
    cmpParticipantsAnnounce($ids[0], 'Zaphod Beeblebrox', 'zaphod', 'public', $brand);
    cmpParticipantsAnnounce($ids[1], 'Tricia McMillan', 'trillian', 'internal', $brand);
    $this->app->forgetScopedInstances();
    $this->withBrand($brand);

    expect($block->resolve(['competitionId' => $competition->id])['teams'][0]['members'])->toBe([
        ['username' => 'zaphod', 'profileUrl' => '/u/zaphod'],
        ['username' => 'trillian', 'profileUrl' => null],
    ]);
});

it('caps the list and says how many teams the competition\'s page has beyond it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    $competition->forceFill(['max_entrants' => null])->save();
    $total = CompetitionBlockReader::MAX_LISTED_TEAMS + 3;
    Entrant::factory()->count($total)->create(['competition_id' => $competition->getKey()]);

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id, 'showMembers' => false]);

    expect($props['teams'])->toHaveCount(CompetitionBlockReader::MAX_LISTED_TEAMS)
        ->and($props['more'])->toBe(3)
        ->and($props['entrants'])->toBe($total);
});

it('answers with the same entries whatever the competition\'s state, called-off ones included', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $competition] = cmpParticipantsCompetition($brand);
    cmpParticipantsTeam($competition, 'Rocket Rascals', [['zaphod', 'Zaphod Beeblebrox']]);
    $block = new CompetitionParticipantsBlock;

    foreach ([CompetitionStatus::SignupClosed, CompetitionStatus::Running, CompetitionStatus::Finished, CompetitionStatus::Cancelled] as $status) {
        $competition->forceFill(['status' => $status])->save();

        expect($block->resolve(['competitionId' => $competition->id])['teams'])->toHaveCount(1);
    }

    $competition->forceFill(['status' => CompetitionStatus::Draft])->save();

    expect($block->resolve(['competitionId' => $competition->id]))->toMatchArray(['found' => false, 'teams' => []]);
});

it('lists nothing for an event that is not publicly listed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $unlisted = competitionListedEvent($brand->getKey(), 'Invite Only', visibility: 'unlisted');
    $competition = Competition::factory()->forEvent($unlisted)->create();
    cmpParticipantsTeam($competition, 'Secret Squad', [['spy', 'Sam Spy']]);

    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id]);

    expect($props)->toMatchArray(['found' => false, 'teams' => [], 'competitionName' => null])
        ->and(json_encode($props))->not->toContain('Secret Squad');
});
