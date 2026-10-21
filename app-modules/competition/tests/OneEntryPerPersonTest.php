<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\AddTeamMember;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\MoveTeamMember;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Models\User;

/**
 * One person, one live entry per competition (D-CMP-48), and the window
 * after signup closes (D-CMP-42): the gap the code had, closed in every door
 * onto a roster, and the rule that only the organizer adds once signup is
 * over.
 *
 * Teams are per event and a person may sit on several of them; what the
 * rule forbids is the same person on two teams that both hold a slot in the
 * same competition. Every refusal below is asked after the matching success,
 * so it cannot pass because the setup was broken.
 *
 * Helper names prefixed: Pest helpers are process-global (`.ai/rules/tests.md`).
 */
function oneEntryCompetition(string $eventId, string $slug = 'main-cup', int $teamSize = 2): Competition
{
    return Competition::factory()->forEvent($eventId)->create([
        'slug' => $slug,
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
    ]);
}

/**
 * A team founded by `$captain`, with `$members` joined by its code.
 *
 * @param  list<string>  $members
 */
function oneEntryTeam(string $brandId, string $eventId, string $name, string $captain, array $members = []): CompetitionTeam
{
    $team = app(CreateTeam::class)->handle($brandId, $eventId, $name, $captain);

    foreach ($members as $member) {
        app(JoinTeamByCode::class)->handle($brandId, (string) $team->refresh()->invite_code, $member);
    }

    return $team->refresh();
}

it('refuses a team whose member already plays for another team of the same competition', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = oneEntryCompetition($eventId);

    $one = competitionEligibleUser($eventId, $brand->id);
    $two = competitionEligibleUser($eventId, $brand->id);
    $shared = competitionEligibleUser($eventId, $brand->id);

    // Both teams carry the shared player; only the first enters.
    $teamA = oneEntryTeam($brand->id, $eventId, 'Alpha', $one, [$shared]);
    $teamB = oneEntryTeam($brand->id, $eventId, 'Bravo', $two, [$shared]);

    app(EnterCompetition::class)->handle($competition, $teamA);

    try {
        app(EnterCompetition::class)->handle($competition, $teamB);
        $this->fail('The second entry of the same person was accepted.');
    } catch (CompetitionEntryException $e) {
        expect($e->playerAlreadyPlayingElsewhere())->toBe($shared)
            ->and($e->teamAlreadyPlayedFor())->toBe($teamA->id)
            ->and($e->getMessage())->toContain('D-CMP-48')
            // A captain is never told which team somebody plays for.
            ->and($e->participantMessage())->not->toContain('Alpha')
            ->and($e->participantMessage())->toBe('Someone on this team already plays for another team in this tournament. Everyone can play for one team per tournament.');
    }

    expect(Entrant::query()->where('competition_id', $competition->id)->pluck('competition_team_id')->all())->toBe([$teamA->id]);
});

it('refuses a join by code that would put somebody into a second live entry', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = oneEntryCompetition($eventId, teamSize: 3);

    $captainA = competitionEligibleUser($eventId, $brand->id);
    $captainB = competitionEligibleUser($eventId, $brand->id);
    $player = competitionEligibleUser($eventId, $brand->id);

    $teamA = oneEntryTeam($brand->id, $eventId, 'Alpha', $captainA);
    $teamB = oneEntryTeam($brand->id, $eventId, 'Bravo', $captainB, [$player]);

    app(EnterCompetition::class)->handle($competition, $teamA);
    app(EnterCompetition::class)->handle($competition, $teamB);

    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, (string) $teamA->invite_code, $player))
        ->toThrow(CompetitionEntryException::class, 'D-CMP-48');

    expect($teamA->refresh()->memberUserIds())->toBe([$captainA])
        ->and($teamB->refresh()->memberUserIds())->toContain($player);
});

it('lets the same person play two different competitions, and one team enter both', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $cs = oneEntryCompetition($eventId, 'cs');
    $fifa = oneEntryCompetition($eventId, 'fifa');

    $captain = competitionEligibleUser($eventId, $brand->id);
    $mate = competitionEligibleUser($eventId, $brand->id);
    $other = competitionEligibleUser($eventId, $brand->id);

    $team = oneEntryTeam($brand->id, $eventId, 'Alpha', $captain, [$mate]);
    $second = oneEntryTeam($brand->id, $eventId, 'Bravo', $other, [$mate]);

    // The same team in both contests, and the mate on a second team in the other one.
    app(EnterCompetition::class)->handle($cs, $team);
    app(EnterCompetition::class)->handle($fifa, $team);

    expect(fn () => app(EnterCompetition::class)->handle($fifa, $second))->toThrow(CompetitionEntryException::class);

    $third = oneEntryCompetition($eventId, 'quake');
    app(EnterCompetition::class)->handle($third, $second);

    expect(Entrant::query()->where('competition_team_id', $second->id)->count())->toBe(1);
});

it('frees the person when their other entry has left the field', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = oneEntryCompetition($eventId, teamSize: 3);

    $captainA = competitionEligibleUser($eventId, $brand->id);
    $captainB = competitionEligibleUser($eventId, $brand->id);
    $player = competitionEligibleUser($eventId, $brand->id);

    $teamA = oneEntryTeam($brand->id, $eventId, 'Alpha', $captainA);
    $teamB = oneEntryTeam($brand->id, $eventId, 'Bravo', $captainB, [$player]);

    app(EnterCompetition::class)->handle($competition, $teamA);
    $entrantB = app(EnterCompetition::class)->handle($competition, $teamB);

    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, (string) $teamA->invite_code, $player))
        ->toThrow(CompetitionEntryException::class);

    // Bravo withdraws: it is no longer a live entry, so the player is free.
    app(WithdrawEntrant::class)->handle($entrantB, WithdrawalReason::OrganizerWithdrew);
    expect($entrantB->refresh()->state)->toBe(EntrantState::Withdrawn);

    app(JoinTeamByCode::class)->handle($brand->id, (string) $teamA->invite_code, $player);

    expect($teamA->refresh()->memberUserIds())->toContain($player);
});

it('refuses the organizer adding, moving or filling in a player who plays elsewhere', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = oneEntryCompetition($eventId, teamSize: 3);

    $captainA = competitionEligibleUser($eventId, $brand->id);
    $captainB = competitionEligibleUser($eventId, $brand->id);
    $player = competitionEligibleUser($eventId, $brand->id);

    $teamA = oneEntryTeam($brand->id, $eventId, 'Alpha', $captainA);
    $teamB = oneEntryTeam($brand->id, $eventId, 'Bravo', $captainB, [$player]);
    $idle = oneEntryTeam($brand->id, $eventId, 'Leerlauf', competitionEligibleUser($eventId, $brand->id), [$player]);
    $spare = oneEntryTeam($brand->id, $eventId, 'Reserve', competitionEligibleUser($eventId, $brand->id));

    $entrantA = app(EnterCompetition::class)->handle($competition, $teamA);
    app(EnterCompetition::class)->handle($competition, $teamB);

    // Add a member at the desk.
    expect(fn () => app(AddTeamMember::class)->handle($teamA, $player))->toThrow(CompetitionEntryException::class, 'D-CMP-48');

    // Fill the incomplete entry from the interested list.
    expect(fn () => app(FillIncompleteEntrant::class)->handle($entrantA, [$player]))->toThrow(CompetitionEntryException::class, 'D-CMP-48');

    // Move him from an idle team onto Alpha: he still plays for Bravo, and the move rolls back whole.
    expect(fn () => app(MoveTeamMember::class)->handle($idle, $teamA, $player))->toThrow(CompetitionEntryException::class, 'D-CMP-48');

    expect($teamA->refresh()->memberUserIds())->toBe([$captainA])
        ->and($idle->refresh()->memberUserIds())->toContain($player);

    // The honest move works: from the team he plays for, onto one that plays nowhere.
    app(MoveTeamMember::class)->handle($teamB, $spare, $player);

    expect($teamB->refresh()->memberUserIds())->not->toContain($player)
        ->and($spare->refresh()->memberUserIds())->toContain($player);
});

it('names the player to the desk and the join form says nothing of the cause', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = oneEntryCompetition($eventId, teamSize: 3);

    $captainA = competitionEligibleUser($eventId, $brand->id);
    $captainB = competitionEligibleUser($eventId, $brand->id);
    $player = User::factory()->create();
    competitionEligibleUser($eventId, $brand->id, (string) $player->getKey());
    competitionParticipantName((string) $player->getKey(), 'Doppelt Dora', 'dora');

    $teamA = oneEntryTeam($brand->id, $eventId, 'Alpha', $captainA);
    $teamB = oneEntryTeam($brand->id, $eventId, 'Bravo', $captainB, [(string) $player->getKey()]);

    app(EnterCompetition::class)->handle($competition, $teamA);
    app(EnterCompetition::class)->handle($competition, $teamB);

    // The player tries Alpha's code: the join form's one sentence, which names no cause.
    $this->actingAs($player)
        ->post('/my/tournaments/join', ['code' => (string) $teamA->invite_code])
        ->assertSessionHasErrors(['code' => 'This code does not work — it is unknown, the team is full, you already play in this tournament, you have no ticket in your own name for this event, or signup has closed.']);

    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants']);

    // The desk is told who it is.
    $this->app->forgetScopedInstances();

    $response = $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competition-teams/'.$teamA->id.'/members', ['userId' => (string) $player->getKey()]);
    $response->assertSessionHasErrors(['entrant' => 'Doppelt Dora already plays for another team in this competition. Move or remove them there first.']);
});

it('refuses a join by code once signup has closed, and leaves the organizer able to add', function (): void {
    // D-CMP-42: after the close only the organizer adds.
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = oneEntryCompetition($eventId, teamSize: 3);

    $captain = competitionEligibleUser($eventId, $brand->id);
    $late = competitionEligibleUser($eventId, $brand->id);
    $helped = competitionEligibleUser($eventId, $brand->id);
    $early = competitionEligibleUser($eventId, $brand->id);

    $team = oneEntryTeam($brand->id, $eventId, 'Alpha', $captain);
    app(EnterCompetition::class)->handle($competition, $team);

    // While signup is open the code works.
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->invite_code, $early);

    // The window closes (the clock, or the organizer, makes no difference).
    $competition->forceFill(['signup_closes_at' => now()->subMinute()])->save();

    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, (string) $team->invite_code, $late))
        ->toThrow(CompetitionEntryException::class, 'is not open');

    expect($team->refresh()->memberUserIds())->not->toContain($late);

    // The organizer's own door stays open, and completes the roster.
    app(AddTeamMember::class)->handle($team, $helped);

    expect($team->refresh()->memberUserIds())->toContain($helped)
        ->and(Entrant::query()->where('competition_team_id', $team->id)->value('state'))->toBe(EntrantState::Registered);
});

it('refuses a state-closed competition the same way, and still lets a team that entered nothing gather', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $competition = oneEntryCompetition($eventId, teamSize: 3);

    $captain = competitionEligibleUser($eventId, $brand->id);
    $gatherer = competitionEligibleUser($eventId, $brand->id);
    $late = competitionEligibleUser($eventId, $brand->id);
    $idleMate = competitionEligibleUser($eventId, $brand->id);

    $team = oneEntryTeam($brand->id, $eventId, 'Alpha', $captain);
    app(EnterCompetition::class)->handle($competition, $team);
    $idle = oneEntryTeam($brand->id, $eventId, 'Leerlauf', $gatherer);

    $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save();

    expect(fn () => app(JoinTeamByCode::class)->handle($brand->id, (string) $team->invite_code, $late))
        ->toThrow(CompetitionEntryException::class);

    // A team that holds a slot nowhere is still being gathered.
    app(JoinTeamByCode::class)->handle($brand->id, (string) $idle->invite_code, $idleMate);

    expect($idle->refresh()->memberUserIds())->toContain($idleMate);

    // …and it cannot enter the closed competition.
    expect(fn () => app(EnterCompetition::class)->handle($competition, $idle))->toThrow(CompetitionEntryException::class, 'is not open');
});

it('hands the signup form the start of each event, to suggest as the close', function (): void {
    // D-CMP-42: no `signup_mode`; the console suggests the event start.
    $brand = $this->withBrand();
    $eventId = competitionConsoleEvent($brand, 'SXLan 2026');
    competitionPublicEvent($brand->id, $eventId);
    $unknown = (string) Str::ulid();

    [, $admin] = competitionOperator();
    $competition = Competition::factory()->forEvent($eventId)->create();

    // `competitionPublicEvent()` announces 2026-11-20 10:00 on Europe/Berlin's wall clock.
    $expected = '2026-11-20T09:00:00+00:00';

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/create')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Create')
            ->where('eventStarts', fn ($starts) => collect($starts)->get($eventId) !== null
                && CarbonImmutable::parse(collect($starts)->get($eventId))->utc()->toIso8601String() === $expected
                && collect($starts)->get($unknown) === null));

    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Edit')
            ->where('eventStarts', fn ($starts) => CarbonImmutable::parse(collect($starts)->get($eventId))->utc()->toIso8601String() === $expected));
});

it('knows no signup_mode', function (): void {
    // D-CMP-42: the window says it. Neither the column, the Data object nor
    // the model carries a mode.
    expect(Schema::hasColumn('competitions', 'signup_mode'))->toBeFalse()
        ->and(property_exists(CompetitionData::class, 'signupMode'))->toBeFalse();
});
