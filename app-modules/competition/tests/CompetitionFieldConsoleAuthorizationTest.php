<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\AddTeamMember;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\DeclineIncompleteEntrant;
use Konventix\Competition\Actions\DisqualifyEntrant;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\MoveTeamMember;
use Konventix\Competition\Actions\RemoveTeamMember;
use Konventix\Competition\Actions\RenameTeam;
use Konventix\Competition\Actions\UndoCheckIn;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Queries\CheckInListQuery;
use Konventix\Competition\Queries\EntrantsAdminQuery;
use Konventix\Competition\Queries\TeamsAdminQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 step 4 for the field of a competition and the check-in desk
 * (addendum §5.1, R26): one denial per Action, the Actions through the
 * dispatcher for the Tournament Admin, the row rule on a sibling brand, and
 * the three console Queries. The pages stay pinned by SignupHttpTest,
 * IncompleteEntrantTest, EntrantPeopleSearchTest and CheckInTest.
 */
it('refuses each field Action to a person without its capability, audited and logged, and writes nothing', function (): void {
    $this->withBrand();
    [$competition, $field] = competitionFieldWithRosters(2);
    $team = CompetitionTeam::query()->findOrFail($field[0]->competition_team_id);
    $other = CompetitionTeam::query()->findOrFail($field[1]->competition_team_id);
    $member = $team->memberUserIds()[0];

    foreach ([
        [FillIncompleteEntrant::class, [$field[0], [(string) Str::ulid()]]],
        [DeclineIncompleteEntrant::class, [$field[0]]],
        [DisqualifyEntrant::class, [$field[0]]],
        [RenameTeam::class, [$team, 'Umbenannt']],
        [AddTeamMember::class, [$team, (string) Str::ulid()]],
        [RemoveTeamMember::class, [$team, $member]],
        [MoveTeamMember::class, [$team, $other, $member]],
        [UndoCheckIn::class, [$field[0]]],
    ] as [$action, $arguments]) {
        competitionAssertDenied($action, ...$arguments);
    }

    expect($team->refresh()->name)->not->toBe('Umbenannt')
        ->and($team->memberUserIds())->toBe([$member])
        ->and($field[0]->refresh()->state)->toBe(EntrantState::Registered);
});

it('runs the field Actions through the dispatcher for the Tournament Admin', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants', 'competition.check-in-entrants']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    [$competition, $field] = competitionFieldWithRosters(3, ['status' => CompetitionStatus::Published]);
    $teams = collect($field)->map(fn (Entrant $entrant): CompetitionTeam => CompetitionTeam::query()->findOrFail($entrant->competition_team_id))->all();
    $moved = $teams[1]->memberUserIds()[0];
    // A move is not a way past §5.1: the player needs a confirmed registration.
    competitionEligibleUser($competition->event_id, (string) $brand->getKey(), $moved);
    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->dispatch(RenameTeam::class, $teams[0], 'Umbenannt')->name)->toBe('Umbenannt');

    $dispatcher->dispatch(CheckInEntrant::class, $field[0]);
    expect($dispatcher->dispatch(UndoCheckIn::class, $field[0]->refresh())->state)->toBe(EntrantState::Registered);

    $dispatcher->dispatch(RemoveTeamMember::class, $teams[2], $teams[2]->memberUserIds()[0]);
    $dispatcher->dispatch(MoveTeamMember::class, $teams[1], $teams[2], $moved);
    expect($teams[2]->memberUserIds())->toBe([$moved]);

    $dispatcher->dispatch(DisqualifyEntrant::class, $field[0]->refresh());
    expect($field[0]->refresh()->state)->toBe(EntrantState::Disqualified);
});

it('runs the incomplete-roster and add-member Actions through the dispatcher for the Tournament Admin', function (): void {
    [$operator, $admin] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $this->activateModule('competition', $brand);
    [$competition, $field] = competitionFieldWithRosters(3, ['status' => CompetitionStatus::Published, 'discipline_id' => Discipline::factory()->teamSize(5)->create()->getKey()]);
    $filler = competitionEligibleUser($competition->event_id, (string) $brand->getKey());
    $newcomer = competitionEligibleUser($competition->event_id, (string) $brand->getKey());
    $field[0]->forceFill(['state' => EntrantState::Incomplete])->save();
    $field[1]->forceFill(['state' => EntrantState::Incomplete])->save();
    $addTo = CompetitionTeam::query()->findOrFail($field[2]->competition_team_id);
    $fillTeam = CompetitionTeam::query()->findOrFail($field[1]->competition_team_id);
    app(BrandContext::class)->forget();
    competitionConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $dispatcher->dispatch(FillIncompleteEntrant::class, $field[1], [$filler]);
    expect($fillTeam->memberUserIds())->toContain($filler);

    $dispatcher->dispatch(AddTeamMember::class, $addTo, $newcomer);
    expect($addTo->memberUserIds())->toContain($newcomer);

    $dispatcher->dispatch(DeclineIncompleteEntrant::class, $field[0]);
    expect($field[0]->refresh()->state)->toBe(EntrantState::Withdrawn);
});

it('answers a sibling brand\'s entrant and team with not found for a brand user', function (): void {
    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->activateModule('competition', $a);
    $this->activateModule('competition', $b);
    $this->withBrand($b);
    [, $field] = competitionFieldWithRosters(2);
    $team = CompetitionTeam::query()->findOrFail($field[0]->competition_team_id);
    app(BrandContext::class)->forget();
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.manage-entrants', 'competition.check-in-entrants']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());

    expect(fn () => app(ActionDispatcher::class)->dispatch(DisqualifyEntrant::class, $field[0]))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(RenameTeam::class, $team, 'Fremd'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(ActionDispatcher::class)->dispatch(UndoCheckIn::class, $field[0]))->toThrow(ModelNotFoundException::class);

    expect($field[0]->refresh()->state)->toBe(EntrantState::Registered)
        ->and($team->refresh()->name)->not->toBe('Fremd');
});

it('refuses each field Query to a person without its capability', function (string $query): void {
    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->query($query, []))->toThrow(AuthorizationDenied::class);
})->with([
    'entrants' => [EntrantsAdminQuery::class],
    'teams' => [TeamsAdminQuery::class],
    'check-in list' => [CheckInListQuery::class],
]);

it('narrows the field Queries to the console scope and the check-in list to the playing states', function (): void {
    [$operator] = competitionOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    [, $mine] = competitionFieldWithRosters(2);
    $mine[1]->forceFill(['state' => EntrantState::Withdrawn])->save();
    $this->withBrand($b);
    competitionFieldWithRosters(2);
    app(BrandContext::class)->forget();
    $user = brandConsoleUser($a, ['platform.access-admin', 'competition.view-competitions', 'competition.check-in-entrants']);
    competitionConsoleSignIn($operator, $user, (string) $a->getKey());
    $dispatcher = app(ActionDispatcher::class);
    $both = [(string) $a->getKey(), (string) $b->getKey()];

    expect($dispatcher->query(EntrantsAdminQuery::class, $both)->count())->toBe(2)
        ->and($dispatcher->query(TeamsAdminQuery::class, $both)->count())->toBe(2)
        ->and($dispatcher->query(CheckInListQuery::class, $both)->pluck('id')->all())->toBe([$mine[0]->id]);
});
