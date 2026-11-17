<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\PairNextSwissRound;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;

/**
 * A Swiss stage played through, round by round, the way the desk does it
 * (#792): record the round at the desk, press "Pair the next round", repeat
 * until the table is final. Before the fix nothing paired round two, so a
 * stage stopped after round one; `PairNextSwissRound` had no caller.
 *
 * Helper names are prefixed `swissTest`: Pest helpers are process-global
 * (.ai/rules/tests.md). Rows are read `withoutBrandScope()` because an
 * admin-host request resolves no brand.
 */
function swissTestUrl(string $path): string
{
    return 'http://admin.tournaments.test/admin'.$path;
}

/**
 * A console account on the installation's operator with the view capability
 * and all four desk capabilities, unless told otherwise.
 *
 * @param  list<string>|null  $permissions
 */
function swissTestAdmin(?array $permissions = null): User
{
    [, $admin] = competitionOperator($permissions ?? [
        'platform.access-admin',
        'competition.view-competitions',
        'competition.check-in-entrants',
        'competition.record-results',
        'competition.correct-results',
        'competition.manage-schedule',
    ]);

    return $admin;
}

/** @return list<CompetitionMatch> */
function swissTestRound(Stage $stage, int $round): array
{
    return CompetitionMatch::withoutBrandScope()
        ->where('stage_id', $stage->getKey())->where('round', $round)->orderBy('position')->get()->all();
}

/** @return list<string> entrant ULIDs, slot order */
function swissTestSides(CompetitionMatch $match): array
{
    return MatchSlot::withoutBrandScope()
        ->where('competition_match_id', $match->getKey())->orderBy('position')->pluck('entrant_id')->map(strval(...))->all();
}

/** Everybody of the stage's round, as `a|b` keys, ids sorted. */
function swissTestPairs(Stage $stage, int $round): array
{
    return array_map(function (CompetitionMatch $match): string {
        $ids = swissTestSides($match);
        sort($ids);

        return implode('|', $ids);
    }, swissTestRound($stage, $round));
}

/** The entrant of the field who sits in no match of the round. */
function swissTestBye(Stage $stage, int $round): ?string
{
    $playing = array_merge(...array_map(swissTestSides(...), swissTestRound($stage, $round)));
    $out = array_values(array_diff(array_map(strval(...), $stage->refresh()->drawn_entrant_ids ?? []), $playing));

    return $out[0] ?? null;
}

/** The desk records every match of a round: the first side wins. */
function swissTestPlayRound($test, Stage $stage, int $round, $admin): void
{
    foreach (swissTestRound($stage, $round) as $match) {
        $test->actingAs($admin)
            ->post(swissTestUrl('/competition-matches/'.$match->getKey().'/record'), [
                'scores' => [1 => 1, 2 => 0],
                'winnerEntrantId' => swissTestSides($match)[0],
            ])
            ->assertSessionHasNoErrors();
        app()->forgetScopedInstances();
    }
}

function swissTestPair($test, Stage $stage, $admin)
{
    $response = $test->actingAs($admin)->post(swissTestUrl('/competition-stages/'.$stage->getKey().'/pair-next-round'));
    app()->forgetScopedInstances();

    return $response;
}

function swissTestStage(int $entrants, array $competition = []): Stage
{
    [$competition] = competitionFieldWithRosters($entrants, $competition);

    return competitionGeneratedStage($competition, 'swiss');
}

it('leaves a Swiss stage at round one until the desk pairs the next round, then plays it to a final table', function (): void {
    $this->withBrand();
    $admin = swissTestAdmin();
    $stage = swissTestStage(8);

    // Eight entrants: ceil(log2 8) = 3 rounds of four matches.
    swissTestPlayRound($this, $stage, 1, $admin);

    // The desk's own record already feeds the table: its request resolves no
    // brand, which once emptied every match's sides and left four zero-win rows.
    expect(Standing::withoutBrandScope()->where('stage_id', $stage->getKey())->sum('wins'))->toBe(4);

    // The bug: a played round one is all there is, and the stage is not done.
    expect(swissTestRound($stage, 2))->toBe([])
        ->and(app(StageCompletion::class)->isDone($stage->refresh()))->toBeFalse();

    foreach ([2, 3] as $round) {
        swissTestPair($this, $stage, $admin)->assertSessionHasNoErrors();

        expect(swissTestRound($stage, $round))->toHaveCount(4)
            ->and(app(StageCompletion::class)->isDone($stage->refresh()))->toBeFalse();

        swissTestPlayRound($this, $stage, $round, $admin);
    }

    // No pairing repeats over three rounds of eight.
    $all = [...swissTestPairs($stage, 1), ...swissTestPairs($stage, 2), ...swissTestPairs($stage, 3)];
    expect($all)->toHaveCount(12)->and(array_unique($all))->toHaveCount(12);

    // Every round played: the stage ends, with a table of everybody.
    $standings = Standing::withoutBrandScope()->where('stage_id', $stage->getKey())->orderBy('placement')->get();

    expect(app(StageCompletion::class)->isDone($stage->refresh()))->toBeTrue()
        ->and($standings)->toHaveCount(8)
        ->and($standings->first()->wins)->toBe(3)
        ->and($standings->sum('wins'))->toBe(12)
        ->and($standings->pluck('placement')->filter(fn ($p) => $p === null))->toHaveCount(0);

    // And a fourth round is refused.
    swissTestPair($this, $stage, $admin)->assertSessionHasErrors('desk');
    expect(swissTestRound($stage, 4))->toBe([]);
});

it('plays an odd field through: the bye scores a win and is never given to the same entrant twice', function (): void {
    $this->withBrand();
    $admin = swissTestAdmin();
    $stage = swissTestStage(5);
    $field = array_map(strval(...), $stage->drawn_entrant_ids);

    // Five entrants: ceil(log2 5) = 3 rounds of two matches and a bye.
    $byes = [swissTestBye($stage, 1)];

    // Round one's bye is the lowest seed (SwissGenerator::generate()).
    expect($byes[0])->toBe($field[4])->and(swissTestRound($stage, 1))->toHaveCount(2);

    swissTestPlayRound($this, $stage, 1, $admin);

    // The bye is a win: it stands in the table with one, ahead of nobody it did not beat.
    app(CalculateStandings::class)->handle($stage->refresh());
    expect(Standing::withoutBrandScope()->where('stage_id', $stage->getKey())->where('entrant_id', $byes[0])->value('wins'))->toBe(1);

    foreach ([2, 3] as $round) {
        swissTestPair($this, $stage, $admin)->assertSessionHasNoErrors();

        expect(swissTestRound($stage, $round))->toHaveCount(2);

        $bye = swissTestBye($stage, $round);
        expect($bye)->not->toBeNull()->and($byes)->not->toContain($bye);
        $byes[] = $bye;

        swissTestPlayRound($this, $stage, $round, $admin);
    }

    $standings = Standing::withoutBrandScope()->where('stage_id', $stage->getKey())->get();

    // Three rounds: 3 byes + 6 matches = 9 wins in all, and the stage is done.
    expect($standings)->toHaveCount(5)
        ->and($standings->sum('wins'))->toBe(9)
        ->and($standings->sum('losses'))->toBe(6)
        ->and(app(StageCompletion::class)->isDone($stage->refresh()))->toBeTrue();

    swissTestPair($this, $stage, $admin)->assertSessionHasErrors('desk');
});

it('refuses to pair while the round is open, once the last round is played, on another format and before the draw', function (): void {
    $this->withBrand();
    $admin = swissTestAdmin();
    $stage = swissTestStage(4, ['status' => CompetitionStatus::Running]);
    // Made before the first admin-host request: it leaves no brand to create them in.
    [$other] = competitionFieldWithRosters(4);
    $bracket = competitionGeneratedStage($other);
    [$later] = competitionFieldWithRosters(4);
    $undrawn = Stage::factory()->format('swiss')->create(['competition_id' => $later->getKey()]);

    // Round one open: nothing is drawn, one desk error.
    swissTestPair($this, $stage, $admin)->assertSessionHasErrors('desk');
    expect(swissTestRound($stage, 2))->toBe([]);

    // One of the two matches played is still an open round.
    $first = swissTestRound($stage, 1)[0];
    $this->actingAs($admin)->post(swissTestUrl('/competition-matches/'.$first->getKey().'/record'), ['scores' => [1 => 1, 2 => 0], 'winnerEntrantId' => swissTestSides($first)[0]])->assertSessionHasNoErrors();
    $this->app->forgetScopedInstances();
    swissTestPair($this, $stage, $admin)->assertSessionHasErrors('desk');
    expect(swissTestRound($stage, 2))->toBe([]);

    // Four entrants are a two-round Swiss: round two is paired, then there is nothing left.
    $second = swissTestRound($stage, 1)[1];
    $this->actingAs($admin)->post(swissTestUrl('/competition-matches/'.$second->getKey().'/record'), ['scores' => [1 => 1, 2 => 0], 'winnerEntrantId' => swissTestSides($second)[0]])->assertSessionHasNoErrors();
    $this->app->forgetScopedInstances();
    swissTestPair($this, $stage, $admin)->assertSessionHasNoErrors();
    swissTestPlayRound($this, $stage, 2, $admin);
    swissTestPair($this, $stage, $admin)->assertSessionHasErrors('desk');
    expect(swissTestRound($stage, 3))->toBe([]);

    // A bracket format never takes a Swiss round.
    swissTestPair($this, $bracket, $admin)->assertSessionHasErrors('desk');

    // A Swiss stage that is not drawn yet has no round to follow.
    swissTestPair($this, $undrawn, $admin)->assertSessionHasErrors('desk');
});

it('refuses to pair a round for a competition that is over', function (): void {
    $this->withBrand();
    $admin = swissTestAdmin();
    $stage = swissTestStage(4);
    swissTestPlayRound($this, $stage, 1, $admin);

    Competition::withoutBrandScope()->whereKey($stage->competition_id)
        ->update(['status' => CompetitionStatus::Cancelled]);

    swissTestPair($this, $stage, $admin)->assertSessionHasErrors('desk');
    expect(swissTestRound($stage, 2))->toBe([]);
});

it('keeps the pairing to the desk power manage-schedule', function (): void {
    $this->withBrand();
    $stage = swissTestStage(4);
    swissTestPlayRound($this, $stage, 1, swissTestAdmin());

    $recorder = swissTestAdmin(['platform.access-admin', 'competition.view-competitions', 'competition.record-results']);

    swissTestPair($this, $stage, $recorder)->assertForbidden();
    expect(swissTestRound($stage, 2))->toBe([]);
});

it('tells the desk where the Swiss stage stands and why the button is off', function (): void {
    $this->withBrand();
    $admin = swissTestAdmin();
    $stage = swissTestStage(4);
    $url = swissTestUrl('/competitions/'.$stage->competition_id.'/desk');

    $swiss = function (array $expected) use ($admin, $url): void {
        $this->actingAs($admin)->get($url)->assertOk()->assertInertia(
            fn (AssertableInertia $page) => $page->where('desk.stage.swiss.round', $expected['round'])
                ->where('desk.stage.swiss.totalRounds', 2)
                ->where('desk.stage.swiss.canPair', $expected['canPair'])
                ->where('desk.stage.swiss.reason', $expected['reason']),
        );
        $this->app->forgetScopedInstances();
    };

    $swiss(['round' => 1, 'canPair' => false, 'reason' => 'round_open']);

    swissTestPlayRound($this, $stage, 1, $admin);
    $swiss(['round' => 1, 'canPair' => true, 'reason' => null]);

    swissTestPair($this, $stage, $admin);
    swissTestPlayRound($this, $stage, 2, $admin);
    $swiss(['round' => 2, 'canPair' => false, 'reason' => 'last_round_played']);
});

it('pairs the next round through the token API, refuses it where the desk refuses, and writes nothing on a dry run', function (): void {
    ['secret' => $secret, 'eventId' => $eventId, 'operator' => $operator, 'brand' => $brand] = competitionApiWorld(['competition.view-competitions', 'competition.manage-schedule']);
    [$competition] = competitionFieldWithRosters(4, ['event_id' => $eventId]);
    $stage = competitionGeneratedStage($competition, 'swiss');
    $headers = apiHeaders($secret);
    $path = competitionApiPath("competition-stages/{$stage->getKey()}:pair-next-round");

    // Round one is open: a 409, nothing drawn.
    $this->postJson($path, [], $headers)->assertStatus(409);
    expect(swissTestRound($stage, 2))->toBe([]);

    foreach (swissTestRound($stage, 1) as $match) {
        app(RecordMatchResult::class)->handle($match, [], swissTestSides($match)[0]);
    }

    // A dry run answers and draws nothing.
    $this->postJson($path.'?dryRun=true', [], $headers)->assertOk()->assertHeader('Konventix-Dry-Run', 'true');
    expect(swissTestRound($stage, 2))->toBe([]);

    $this->postJson($path, [], $headers)->assertOk()->assertJsonPath('data.id', $stage->getKey())->assertJsonPath('data.format', 'swiss');
    expect(swissTestRound($stage, 2))->toHaveCount(2);

    // The same call again: round two is open now.
    $this->postJson($path, [], $headers)->assertStatus(409);
    expect(swissTestRound($stage, 3))->toBe([]);

    // Another brand's stage is not there; a token without manage-schedule is refused.
    $other = competitionApiOtherBrand($operator);
    app(BrandContext::class)->set($other['brand']);
    [$foreign] = competitionFieldWithRosters(4, ['event_id' => $other['eventId']]);
    $foreignStage = competitionGeneratedStage($foreign, 'swiss');
    app(BrandContext::class)->set($brand);

    $this->postJson(competitionApiPath("competition-stages/{$foreignStage->getKey()}:pair-next-round"), [], $headers)->assertNotFound();
    $this->postJson(competitionApiPath('competition-stages/'.Str::ulid().':pair-next-round'), [], $headers)->assertNotFound();

    [, , $viewer] = [null, null, apiTokenFor(['competition.view-competitions'])];
    $this->postJson($path, [], apiHeaders($viewer[2]))->assertForbidden();
});

it('offers the Swiss pairing as an MCP tool', function (): void {
    $names = collect(app(McpToolRegistry::class)->all())->map(fn ($tool) => $tool->name)->all();

    expect($names)->toContain('pair_next_swiss_round');
});

it('pairs by calling the Action directly with the same refusals', function (): void {
    $this->withBrand();
    $stage = swissTestStage(4);

    expect(fn () => app(PairNextSwissRound::class)->handle($stage->fresh()))
        ->toThrow(StageDrawRefusedException::class);
    expect(Entrant::withoutBrandScope()->count())->toBe(4)
        ->and(CompetitionMatch::withoutBrandScope()->where('state', MatchState::Pending->value)->count())->toBe(2);
});
