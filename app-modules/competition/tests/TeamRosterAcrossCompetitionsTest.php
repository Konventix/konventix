<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Actions\AddTeamMember;
use Konventix\Competition\Actions\CloseSignup;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\LeaveTeam;
use Konventix\Competition\Actions\MoveTeamMember;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Support\DeskRefusal;
use Konventix\Identity\Models\User;

/**
 * Teams across competitions (0.45.0, #775, #776, #777): what a team's entry in
 * one competition does to its roster in another.
 *
 * - **D-CMP-59:** an entry binds a roster only while its competition is not
 *   `finished` or `cancelled`, in every door onto a roster.
 * - **D-CMP-60:** once the code matches a team, the join form names the
 *   reason; an unknown code names nothing.
 * - **D-CMP-61:** entering with a team that is live in a competition of
 *   another team size is refused, with that competition's name.
 *
 * `Identity\Models\User` appears here because `actingAs()` needs a real
 * account row (see `SignupHttpTest`). Helpers are prefixed `acrossTeams`.
 */
function acrossTeamsCompetition(string $brandId, string $eventId, string $name, int $teamSize, CompetitionStatus $status = CompetitionStatus::Published): Competition
{
    competitionPublicEvent($brandId, $eventId);

    return Competition::factory()->forEvent($eventId)->status($status)->create([
        'name' => $name,
        'slug' => Str::slug($name),
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
    ]);
}

function acrossTeamsPlayer(string $eventId, string $brandId): User
{
    $user = User::factory()->create();

    competitionEligibleUser($eventId, $brandId, (string) $user->getKey());

    return $user;
}

function acrossTeamsTeam(string $brandId, string $eventId, string $name, User $captain): CompetitionTeam
{
    return app(CreateTeam::class)->handle($brandId, $eventId, $name, (string) $captain->getKey());
}

function acrossTeamsEnd(Competition $competition, CompetitionStatus $status): void
{
    $competition->forceFill(['status' => $status])->save();
}

/*
 * ---------------------------------------------------------------------------
 * #775 (D-CMP-59): finished and cancelled entries do not bind a roster
 * ---------------------------------------------------------------------------
 */

dataset('over', [
    'finished' => [CompetitionStatus::Finished],
    'cancelled' => [CompetitionStatus::Cancelled],
]);

it('lets a team from an over 1v1 enter a 2v2 and take members by code, at the desk, from the interested list and by a move', function (CompetitionStatus $over): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $solo = acrossTeamsCompetition($brand->id, $eventId, 'Solo Cup', 1);
    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);

    $captain = acrossTeamsPlayer($eventId, $brand->id);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Alt', $captain);
    app(EnterCompetition::class)->handle($solo, $team);

    acrossTeamsEnd($solo, $over);

    $entrant = app(EnterCompetition::class)->handle($duo, $team);
    expect($entrant->state)->toBe(EntrantState::Incomplete);

    // By code: the old competition's closed signup and team size of one no longer refuse.
    $joiner = acrossTeamsPlayer($eventId, $brand->id);
    $this->actingAs($joiner)
        ->post('/my/tournaments/join', ['code' => (string) $team->refresh()->invite_code])
        ->assertSessionHasNoErrors();

    expect($team->refresh()->memberUserIds())->toContain((string) $joiner->getKey())
        ->and($entrant->refresh()->state)->toBe(EntrantState::Registered);

    // A leave works and the entry drops back to incomplete.
    app(LeaveTeam::class)->handle($team, (string) $joiner->getKey());
    expect($entrant->refresh()->state)->toBe(EntrantState::Incomplete);

    // At the desk.
    $added = competitionEligibleUser($eventId, $brand->id);
    app(AddTeamMember::class)->handle($team, $added);
    expect($entrant->refresh()->state)->toBe(EntrantState::Registered);

    app(LeaveTeam::class)->handle($team, $added);

    // From the interested list, once signup is shut.
    $interested = competitionEligibleUser($eventId, $brand->id);
    competitionParticipantName($interested, 'Interessiert', 'interessiert');
    app(ExpressInterest::class)->handle($duo, $interested, null);
    app(CloseSignup::class)->handle($duo);
    app(FillIncompleteEntrant::class)->handle($entrant->refresh(), [$interested]);
    expect($entrant->refresh()->state)->toBe(EntrantState::Registered);

    app(LeaveTeam::class)->handle($team, $interested);

    // By a move from another team.
    $other = acrossTeamsTeam($brand->id, $eventId, 'Andere', acrossTeamsPlayer($eventId, $brand->id));
    $mover = competitionEligibleUser($eventId, $brand->id);
    app(AddTeamMember::class)->handle($other, $mover);
    app(MoveTeamMember::class)->handle($other, $team, $mover);

    expect($team->refresh()->memberUserIds())->toContain($mover)
        ->and($entrant->refresh()->state)->toBe(EntrantState::Registered);
})->with('over');

it('keeps refusing while the 1v1 still runs: the team cannot grow, and says which competition limits it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $solo = acrossTeamsCompetition($brand->id, $eventId, 'Solo Cup', 1);
    $captain = acrossTeamsPlayer($eventId, $brand->id);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Alt', $captain);
    app(EnterCompetition::class)->handle($solo, $team);

    $joiner = acrossTeamsPlayer($eventId, $brand->id);

    $this->actingAs($joiner)
        ->post('/my/tournaments/join', ['code' => (string) $team->refresh()->invite_code])
        ->assertSessionHasErrors(['code' => 'This team is full: the team size in Solo Cup is 1.']);

    expect(fn () => app(AddTeamMember::class)->handle($team, competitionEligibleUser($eventId, $brand->id)))
        ->toThrow(CompetitionEntryException::class);
});

it('does not read a finished competition as "plays elsewhere" for somebody who played for another team there', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $solo = acrossTeamsCompetition($brand->id, $eventId, 'Solo Cup', 1);
    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);

    // Mia played for "Alt" in the solo cup; "Neu" enters the duo cup and takes her.
    $mia = acrossTeamsPlayer($eventId, $brand->id);
    $alt = acrossTeamsTeam($brand->id, $eventId, 'Alt', $mia);
    app(EnterCompetition::class)->handle($solo, $alt);
    acrossTeamsEnd($solo, CompetitionStatus::Finished);

    $neu = acrossTeamsTeam($brand->id, $eventId, 'Neu', acrossTeamsPlayer($eventId, $brand->id));
    app(EnterCompetition::class)->handle($duo, $neu);

    $this->actingAs($mia)
        ->post('/my/tournaments/join', ['code' => (string) $neu->refresh()->invite_code])
        ->assertSessionHasNoErrors();

    expect($neu->refresh()->memberUserIds())->toContain((string) $mia->getKey());
});

/*
 * ---------------------------------------------------------------------------
 * #776 (D-CMP-60): the join form names the reason once the code matches
 * ---------------------------------------------------------------------------
 */

it('says "this code does not exist" for an unknown code and nothing about any team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Geheim', acrossTeamsPlayer($eventId, $brand->id));
    app(EnterCompetition::class)->handle($duo, $team);

    $this->actingAs(acrossTeamsPlayer($eventId, $brand->id))
        ->post('/my/tournaments/join', ['code' => 'ZZZZZZZZ'])
        ->assertSessionHasErrors(['code' => 'This code does not exist. Check the spelling.']);

    expect(session('errors')->first('code'))->not->toContain('Duo Cup')->not->toContain('Geheim');
});

it('names the team size and the competition when the team is full', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Voll', acrossTeamsPlayer($eventId, $brand->id));
    app(AddTeamMember::class)->handle($team, competitionEligibleUser($eventId, $brand->id));
    app(EnterCompetition::class)->handle($duo, $team);

    $this->actingAs(acrossTeamsPlayer($eventId, $brand->id))
        ->post('/my/tournaments/join', ['code' => (string) $team->refresh()->invite_code])
        ->assertSessionHasErrors(['code' => 'This team is full: the team size in Duo Cup is 2.']);
});

it('names the competition where the joiner already plays for another team, and not that team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);
    $player = acrossTeamsPlayer($eventId, $brand->id);

    $mine = acrossTeamsTeam($brand->id, $eventId, 'Meins', $player);
    app(EnterCompetition::class)->handle($duo, $mine);

    $other = acrossTeamsTeam($brand->id, $eventId, 'Fremd', acrossTeamsPlayer($eventId, $brand->id));
    app(EnterCompetition::class)->handle($duo, $other);

    $this->actingAs($player)
        ->post('/my/tournaments/join', ['code' => (string) $other->refresh()->invite_code])
        ->assertSessionHasErrors(['code' => 'You already play for another team in Duo Cup.']);

    expect(session('errors')->first('code'))->not->toContain('Meins');
});

it('says a ticket in the joiner\'s own name is missing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Offen', acrossTeamsPlayer($eventId, $brand->id));
    app(EnterCompetition::class)->handle($duo, $team);

    $this->actingAs(User::factory()->create())
        ->post('/my/tournaments/join', ['code' => (string) $team->refresh()->invite_code])
        ->assertSessionHasErrors(['code' => 'You need a ticket in your own name for this event.']);
});

it('names the competition whose signup has closed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Zu', acrossTeamsPlayer($eventId, $brand->id));
    app(EnterCompetition::class)->handle($duo, $team);
    app(CloseSignup::class)->handle($duo);

    $this->actingAs(acrossTeamsPlayer($eventId, $brand->id))
        ->post('/my/tournaments/join', ['code' => (string) $team->refresh()->invite_code])
        ->assertSessionHasErrors(['code' => 'Signup for Duo Cup is closed.']);
});

it('says the joiner is already on the team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $captain = acrossTeamsPlayer($eventId, $brand->id);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Daheim', $captain);

    $this->actingAs($captain)
        ->post('/my/tournaments/join', ['code' => (string) $team->invite_code])
        ->assertSessionHasErrors(['code' => 'You are already on this team.']);
});

/*
 * ---------------------------------------------------------------------------
 * #777 (D-CMP-61): entering with a team of another team size
 * ---------------------------------------------------------------------------
 */

it('refuses entering a 2v2 with a team that still plays a 1v1, names the 1v1 and offers a new team', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $solo = acrossTeamsCompetition($brand->id, $eventId, 'Solo Cup', 1);
    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);

    $captain = acrossTeamsPlayer($eventId, $brand->id);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Alt', $captain);
    app(EnterCompetition::class)->handle($solo, $team);

    $this->actingAs($captain)
        ->post('/tournaments/'.$duo->getKey().'/entries', ['teamId' => (string) $team->getKey()])
        ->assertSessionHasErrors([
            'teamId' => 'Your team already plays in Solo Cup with team size 1. Create a new team for this tournament.',
            'newTeam' => '1',
        ]);

    expect(Entrant::withoutBrandScope()->where('competition_id', $duo->getKey())->count())->toBe(0);

    // The desk and the token API answer in their own sentence (`DeskRefusal`, `AddEntrant`).
    try {
        app(EnterCompetition::class)->handle($duo, $team);
    } catch (CompetitionEntryException $e) {
        expect($e->deskMessage())->toBe('This team already plays in Solo Cup with team size 1, and this competition has team size 2. Create a new team for it.')
            ->and(DeskRefusal::of($e, deskWording: true)->errors()['entrant'][0])->toBe($e->deskMessage());

        return;
    }

    $this->fail('The entry should have been refused.');
});

it('allows the 2v2 once the 1v1 is over, whether finished or cancelled', function (CompetitionStatus $over): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $solo = acrossTeamsCompetition($brand->id, $eventId, 'Solo Cup', 1);
    $duo = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);

    $captain = acrossTeamsPlayer($eventId, $brand->id);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Alt', $captain);
    app(EnterCompetition::class)->handle($solo, $team);
    acrossTeamsEnd($solo, $over);

    $this->actingAs($captain)
        ->post('/tournaments/'.$duo->getKey().'/entries', ['teamId' => (string) $team->getKey()])
        ->assertSessionHasNoErrors();

    expect(Entrant::withoutBrandScope()->where('competition_id', $duo->getKey())->count())->toBe(1);
})->with('over');

it('allows entering a second competition of the same team size', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = (string) Str::ulid();

    $first = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup', 2);
    $second = acrossTeamsCompetition($brand->id, $eventId, 'Duo Cup Zwei', 2);

    $captain = acrossTeamsPlayer($eventId, $brand->id);
    $team = acrossTeamsTeam($brand->id, $eventId, 'Beide', $captain);
    app(AddTeamMember::class)->handle($team, competitionEligibleUser($eventId, $brand->id));

    app(EnterCompetition::class)->handle($first, $team);

    $this->actingAs($captain)
        ->post('/tournaments/'.$second->getKey().'/entries', ['teamId' => (string) $team->getKey()])
        ->assertSessionHasNoErrors();

    expect(Entrant::withoutBrandScope()->where('competition_team_id', $team->getKey())->count())->toBe(2);
});
