<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\AddEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\RenameTeam;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Teams\TeamNames;

/**
 * Team names are unique within a competition, not within an event (#798,
 * D-CMP-74): the desk's 1v1 auto-team carries the person's handle in every
 * competition of the event; two teams "XYZ" of different competitions block
 * nothing; two in one competition are refused, on every path that puts a team
 * on a field or renames one. Helpers are prefixed `teamNames`.
 */

/** @return array{0: string, 1: Competition, 2: Competition} an event with two competitions of `$teamSize` */
function teamNamesEvent(string $brandId, int $teamSize = 1): array
{
    $eventId = (string) Str::ulid();
    $discipline = Discipline::factory()->teamSize($teamSize)->create();

    $first = Competition::factory()->create(['discipline_id' => $discipline->getKey(), 'event_id' => $eventId, 'slug' => 'first']);
    $second = Competition::factory()->create(['discipline_id' => $discipline->getKey(), 'event_id' => $eventId, 'slug' => 'second']);

    return [$eventId, $first, $second];
}

function teamNamesPlayer(Competition $competition, ?string $handle = null): string
{
    $userId = competitionEligibleUser($competition->event_id, $competition->brand_id);

    if ($handle !== null) {
        competitionParticipantName($userId, 'Real '.ucfirst($handle), $handle);
    }

    return $userId;
}

it('lets the desk add the same person to two competitions of one event under their handle', function (): void {
    $brand = $this->withBrand();
    [, $first, $second] = teamNamesEvent($brand->id);
    $userId = teamNamesPlayer($first, 'anna');

    $one = app(AddEntrant::class)->handle($first, $userId);
    $two = app(AddEntrant::class)->handle($second, $userId);

    expect($one->team->name)->toBe('anna')
        ->and($two->team->name)->toBe('anna')
        ->and($one->competition_team_id)->not->toBe($two->competition_team_id);
});

it('lets two teams of one name play in different competitions, and refuses the second in the same one, with a free variant', function (): void {
    $brand = $this->withBrand();
    [, $first, $second] = teamNamesEvent($brand->id, 2);
    $cora = teamNamesPlayer($first);
    $max = teamNamesPlayer($first);
    $ina = teamNamesPlayer($first);

    app(AddEntrant::class)->handle($first, $cora, 'Griffins');
    app(AddEntrant::class)->handle($second, $max, 'Griffins');

    // Case and spaces do not make a different name.
    try {
        app(AddEntrant::class)->handle($first, $ina, '  griffINS ');
        $this->fail('the second Griffins entered');
    } catch (ValidationException $e) {
        expect($e->errors()['name'][0])->toContain('"griffINS"')->toContain('"griffINS-2"');
    }

    expect(Entrant::withoutBrandScope()->where('competition_id', $first->getKey())->count())->toBe(1);

    app(AddEntrant::class)->handle($first, $ina, 'Griffins-2');
    expect(Entrant::withoutBrandScope()->where('competition_id', $first->getKey())->count())->toBe(2);
});

it('answers a clash on the desk as a field error through the console form', function (): void {
    $brand = $this->withBrand();
    [, $first] = teamNamesEvent($brand->id, 2);
    [, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants']);
    $url = 'http://admin.tournaments.test/admin/competitions/'.$first->getKey().'/entrants';
    $first->forceFill(['status' => CompetitionStatus::Published])->save();

    $a = teamNamesPlayer($first);
    $b = teamNamesPlayer($first);

    $this->actingAs($admin)->post($url, ['userId' => $a, 'name' => 'Griffins'])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $this->actingAs($admin)->post($url, ['userId' => $b, 'name' => 'griffins'])->assertSessionHasErrors('name');
});

it('refuses a player entering a team whose name another entry of the competition holds, and lets it into another competition', function (): void {
    $brand = $this->withBrand();
    [$eventId, $first, $second] = teamNamesEvent($brand->id, 1);
    $one = teamNamesPlayer($first);
    $two = teamNamesPlayer($first);

    // Two teams of the same name now exist in one event.
    $teamOne = app(CreateTeam::class)->handle($brand->id, $eventId, 'XYZ', $one);
    $teamTwo = app(CreateTeam::class)->handle($brand->id, $eventId, 'XYZ', $two);

    app(EnterCompetition::class)->handle($first, $teamOne);

    try {
        app(EnterCompetition::class)->handle($first, $teamTwo);
        $this->fail('the second XYZ entered');
    } catch (CompetitionEntryException $e) {
        expect($e->participantMessage())->toContain('"XYZ"')->toContain('"XYZ-2"');
    }

    app(EnterCompetition::class)->handle($second, $teamTwo);

    expect(Entrant::withoutBrandScope()->count())->toBe(2);
});

it('frees a name when its entry withdraws', function (): void {
    $brand = $this->withBrand();
    [$eventId, $first] = teamNamesEvent($brand->id, 1);
    $one = teamNamesPlayer($first);
    $two = teamNamesPlayer($first);

    $entrant = app(EnterCompetition::class)->handle($first, app(CreateTeam::class)->handle($brand->id, $eventId, 'XYZ', $one));
    app(WithdrawEntrant::class)->handle($entrant, WithdrawalReason::OrganizerWithdrew);

    $again = app(EnterCompetition::class)->handle($first, app(CreateTeam::class)->handle($brand->id, $eventId, 'xyz', $two));

    expect($again->state->value)->not->toBe('withdrawn');
});

it('checks a rename in every competition the team plays in, and offers a variant', function (): void {
    $brand = $this->withBrand();
    [$eventId, $first, $second] = teamNamesEvent($brand->id, 1);
    $one = teamNamesPlayer($first);
    $two = teamNamesPlayer($first);

    $teamOne = app(CreateTeam::class)->handle($brand->id, $eventId, 'Alpha', $one);
    $teamTwo = app(CreateTeam::class)->handle($brand->id, $eventId, 'Beta', $two);
    app(EnterCompetition::class)->handle($first, $teamOne);
    app(EnterCompetition::class)->handle($second, $teamOne);
    app(EnterCompetition::class)->handle($second, $teamTwo);

    // Beta plays in `second` with Alpha: Alpha's rename to "beta" clashes there only.
    try {
        app(RenameTeam::class)->handle($teamOne, 'beta');
        $this->fail('the rename clashed with nothing');
    } catch (ValidationException $e) {
        expect($e->errors()['name'][0])->toContain('"beta-2"');
    }

    expect($teamOne->refresh()->name)->toBe('Alpha');

    // Its own name again is no clash, and a name free in both is fine.
    app(RenameTeam::class)->handle($teamOne, 'Alpha');
    app(RenameTeam::class)->handle($teamOne, 'Gamma');
    expect($teamOne->refresh()->name)->toBe('Gamma');

    // A team entered nowhere holds no name against anybody.
    $idle = app(CreateTeam::class)->handle($brand->id, $eventId, 'Gamma', teamNamesPlayer($first));
    expect($idle->name)->toBe('Gamma');
});

it('does not touch names when somebody joins by code or is moved', function (): void {
    $brand = $this->withBrand();
    [$eventId, $first] = teamNamesEvent($brand->id, 2);
    $captain = teamNamesPlayer($first);
    $joiner = teamNamesPlayer($first);

    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Griffins', $captain);
    app(EnterCompetition::class)->handle($first, $team);
    app(JoinTeamByCode::class)->handle($brand->id, $team->invite_code, $joiner);

    expect($team->refresh()->name)->toBe('Griffins')->and($team->memberUserIds())->toHaveCount(2);
});

it('suggests the first free variant and compares trimmed and case-insensitively', function (): void {
    $brand = $this->withBrand();
    [$eventId, $first] = teamNamesEvent($brand->id, 1);

    foreach (['Griffins', 'Griffins-2'] as $name) {
        app(EnterCompetition::class)->handle($first, app(CreateTeam::class)->handle($brand->id, $eventId, $name, teamNamesPlayer($first)));
    }

    $names = app(TeamNames::class);

    expect($names->isTaken($brand->id, (string) $first->getKey(), "  GRIFFINS\t"))->toBeTrue()
        ->and($names->isTaken($brand->id, (string) $first->getKey(), 'Griffin'))->toBeFalse()
        ->and($names->suggest($brand->id, [(string) $first->getKey()], 'griffins'))->toBe('griffins-3')
        ->and(TeamNames::normalize(' Ä  b '))->toBe('ä b');
});

it('drops the event-wide unique index on the team name, so the old rule is gone at the database too', function (): void {
    $brand = $this->withBrand();
    [$eventId] = teamNamesEvent($brand->id, 1);

    app(CreateTeam::class)->handle($brand->id, $eventId, 'Same', teamNamesPlayerFor($eventId, $brand->id));
    app(CreateTeam::class)->handle($brand->id, $eventId, 'Same', teamNamesPlayerFor($eventId, $brand->id));

    expect(CompetitionTeam::withoutBrandScope()->where('name', 'Same')->count())->toBe(2);
});

function teamNamesPlayerFor(string $eventId, string $brandId): string
{
    return competitionEligibleUser($eventId, $brandId);
}

it('answers through the token API: the same person in two competitions of one event, and a taken name as validation_failed', function (): void {
    ['secret' => $secret, 'eventId' => $eventId] = competitionApiWorld(['competition.view-competitions', 'competition.manage-competitions', 'competition.manage-entrants']);
    $one = competitionApiDraft($eventId, CompetitionStatus::Published);
    $two = competitionApiDraft($eventId, CompetitionStatus::Published, ['slug' => 'second-cup', 'name' => 'Second Cup']);
    $anna = competitionEligibleUser($eventId, $one->brand_id);
    competitionParticipantName($anna, 'Real Anna', 'anna');
    $bob = competitionEligibleUser($eventId, $one->brand_id);
    competitionParticipantName($bob, 'Real Bob', 'bob');

    $this->postJson(competitionApiPath("competitions/{$one->getKey()}/entrants"), ['userId' => $anna], apiHeaders($secret))->assertCreated();
    $this->postJson(competitionApiPath("competitions/{$two->getKey()}/entrants"), ['userId' => $anna], apiHeaders($secret))->assertCreated();

    $this->postJson(competitionApiPath("competitions/{$one->getKey()}/entrants"), ['userId' => $bob, 'name' => 'ANNA'], apiHeaders($secret))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('name');

    expect(Entrant::withoutBrandScope()->count())->toBe(2);
});

it('refuses to bring the event-wide unique index back while two teams of one event share a name, and says which', function (): void {
    $brand = $this->withBrand();
    [$eventId] = teamNamesEvent($brand->id, 1);

    app(CreateTeam::class)->handle($brand->id, $eventId, 'Same', teamNamesPlayerFor($eventId, $brand->id));
    app(CreateTeam::class)->handle($brand->id, $eventId, 'Same', teamNamesPlayerFor($eventId, $brand->id));

    $migration = require base_path('app-modules/competition/database/migrations/2026_11_18_110000_drop_team_name_unique_index_from_competition_teams_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'are called "Same"');
});
