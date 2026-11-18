<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\DisqualifyEntrant;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\ResetStage;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Competition\Seeding\SwissRounds;
use Konventix\Competition\Standings\Calculators\SwissStandingsCalculator;
use Konventix\Competition\Standings\MatchOutcome;
use Konventix\Competition\Standings\MatchSide;
use Konventix\Competition\Standings\StandingsEntrant;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * A Swiss stage with latecomers, withdrawals and draws (#793, D-CMP-64,
 * D-CMP-68..71): the stage played through at the desk the way chess is run at
 * a LAN. Helper names are prefixed `swissLate`: Pest helpers are
 * process-global (.ai/rules/tests.md).
 */
function swissLateUrl(string $path): string
{
    return 'http://admin.tournaments.test/admin'.$path;
}

function swissLateAdmin(): User
{
    [, $admin] = competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        'competition.check-in-entrants',
        'competition.record-results',
        'competition.correct-results',
        'competition.manage-schedule',
        'competition.manage-entrants',
    ]);

    return $admin;
}

/**
 * A running competition of `$entrants` solo players with a drawn Swiss stage
 * (round one paired), as the desk leaves it after "Start".
 *
 * @param  array<string, mixed>  $settings  the stage's settings
 * @param  array<string, mixed>  $disciplineAttributes
 * @return array{0: Competition, 1: Stage}
 */
function swissLateRunning(int $entrants, array $settings = [], array $disciplineAttributes = []): array
{
    $discipline = Discipline::factory()->teamSize(1)->create($disciplineAttributes);
    [$competition] = competitionFieldWithRosters($entrants, ['discipline_id' => $discipline->getKey()]);

    $stage = Stage::factory()->format('swiss', $settings)->create(['competition_id' => $competition->getKey()]);
    app(GenerateBracket::class)->handle($stage);

    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    return [$competition->refresh(), $stage->refresh()];
}

/** @return list<CompetitionMatch> */
function swissLateRound(Stage $stage, int $round): array
{
    return CompetitionMatch::withoutBrandScope()
        ->where('stage_id', $stage->getKey())->where('round', $round)->orderBy('position')->get()->all();
}

/** @return list<string> entrant ULIDs, slot order */
function swissLateSides(CompetitionMatch $match): array
{
    return MatchSlot::withoutBrandScope()
        ->where('competition_match_id', $match->getKey())->orderBy('position')->pluck('entrant_id')->map(strval(...))->all();
}

/** @return list<string> every entrant sitting in a match of the round */
function swissLatePlaying(Stage $stage, int $round): array
{
    return array_merge([], ...array_map(swissLateSides(...), swissLateRound($stage, $round)));
}

/** @return list<string> "a|b" keys, ids sorted */
function swissLatePairs(Stage $stage, int $round): array
{
    return array_map(function (CompetitionMatch $match): string {
        $ids = swissLateSides($match);
        sort($ids);

        return implode('|', $ids);
    }, swissLateRound($stage, $round));
}

/**
 * The desk records every match of a round still open: the first side wins,
 * or the match is a draw when `$draw` is set.
 */
function swissLatePlayRound($test, Stage $stage, int $round, User $admin, bool $draw = false): void
{
    foreach (swissLateRound($stage, $round) as $match) {
        if ($match->refresh()->state->value === 'finished') {
            continue;
        }

        $sides = swissLateSides($match);

        $test->actingAs($admin)
            ->post(swissLateUrl('/competition-matches/'.$match->getKey().'/record'), $draw
                ? ['scores' => [1 => 1, 2 => 1]]
                : ['scores' => [1 => 1, 2 => 0], 'winnerEntrantId' => $sides[0]])
            ->assertSessionHasNoErrors();
        app()->forgetScopedInstances();
    }
}

function swissLatePair($test, Stage $stage, User $admin)
{
    $response = $test->actingAs($admin)->post(swissLateUrl('/competition-stages/'.$stage->getKey().'/pair-next-round'));
    app()->forgetScopedInstances();

    return $response;
}

/** The organizer adds a person who holds a ticket in their own name. */
function swissLateAdd($test, Competition $competition, User $admin, string $handle)
{
    $userId = competitionEligibleUser($competition->event_id, $competition->brand_id);
    competitionParticipantName($userId, 'Real '.ucfirst($handle), $handle);

    $response = $test->actingAs($admin)->post(
        swissLateUrl('/competitions/'.$competition->getKey().'/entrants'),
        ['userId' => $userId],
    );
    app()->forgetScopedInstances();

    return $response;
}

/** @return array<string, Standing> by entrant id */
function swissLateTable(Stage $stage): array
{
    return Standing::withoutBrandScope()->where('stage_id', $stage->getKey())->get()->keyBy('entrant_id')->all();
}

function swissLateRetire(string $class, Entrant $entrant, ?WithdrawalReason $reason = null): void
{
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('competition:test'));

    $reason === null
        ? $dispatcher->dispatch($class, $entrant)
        : $dispatcher->dispatch($class, $entrant, $reason);
    app()->forgetScopedInstances();
}

// ---------------------------------------------------------------------------
// More Swiss: an odd field, withdrawals, a disqualification
// ---------------------------------------------------------------------------

it('plays a field of seven over every round: one bye each time, never twice for one entrant, no pairing repeated', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [, $stage] = swissLateRunning(7);
    $field = array_map(strval(...), $stage->drawn_entrant_ids);

    $byes = [];
    $pairs = [];

    // ceil(log2 7) = 3 rounds of three matches and a bye.
    foreach ([1, 2, 3] as $round) {
        if ($round > 1) {
            swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
        }

        $sitting = array_values(array_diff($field, swissLatePlaying($stage, $round)));
        expect($sitting)->toHaveCount(1)->and(swissLateRound($stage, $round))->toHaveCount(3);

        $byes[] = $sitting[0];
        $pairs = [...$pairs, ...swissLatePairs($stage, $round)];

        swissLatePlayRound($this, $stage, $round, $admin);
    }

    expect(array_unique($byes))->toHaveCount(3)
        ->and(array_unique($pairs))->toHaveCount(9);

    // Nine wins from games plus three from byes, and the byes show in no column but wins.
    $table = swissLateTable($stage->refresh());
    expect($table)->toHaveCount(7)
        ->and(array_sum(array_map(fn (Standing $row): int => $row->wins, $table)))->toBe(12)
        ->and(app(StageCompletion::class)->isDone($stage))->toBeTrue();
});

it('gives a withdrawn entrant no byes and no pairing, and keeps the games they played for their opponents', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [, $stage] = swissLateRunning(6);
    $field = array_map(strval(...), $stage->drawn_entrant_ids);

    swissLatePlayRound($this, $stage, 1, $admin);

    // The seed-2 entrant lost round one to seed 1; they leave after it.
    $leaver = Entrant::withoutBrandScope()->findOrFail($field[1]);
    swissLateRetire(WithdrawEntrant::class, $leaver, WithdrawalReason::OrganizerWithdrew);

    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    // Five are left: two matches and one bye, the leaver in neither.
    expect(swissLatePlaying($stage, 2))->not->toContain($field[1])->toHaveCount(4);

    swissLatePlayRound($this, $stage, 2, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
    swissLatePlayRound($this, $stage, 3, $admin);

    $table = swissLateTable($stage->refresh());

    // Not in the table, and not credited a bye in round two or three.
    expect($table)->not->toHaveKey($field[1])->toHaveCount(5);
    expect(swissLatePlaying($stage, 3))->not->toContain($field[1]);

    // The first-seeded winner of round one still holds that win: three games, three wins.
    expect($table[$field[0]]->wins)->toBe(3);

    // Round one: 3 wins; rounds two and three: 2 matches and one bye each, so 3 wins a round.
    expect(array_sum(array_map(fn (Standing $row): int => $row->wins, $table)))->toBe(9);
});

it('forfeits a withdrawn entrant\'s open match to the opponent, who keeps the win, and pairs round three without them', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [, $stage] = swissLateRunning(6);

    swissLatePlayRound($this, $stage, 1, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    $match = swissLateRound($stage, 2)[0];
    [$stays, $leaves] = swissLateSides($match);

    swissLateRetire(WithdrawEntrant::class, Entrant::withoutBrandScope()->findOrFail($leaves), WithdrawalReason::OrganizerWithdrew);

    // The forfeit is a recorded result for the one who stayed.
    expect($match->refresh()->state->value)->toBe('finished')
        ->and($match->winner_entrant_id)->toBe($stays);

    swissLatePlayRound($this, $stage, 2, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    $table = swissLateTable($stage->refresh());

    expect($table)->not->toHaveKey($leaves)
        ->and(swissLatePlaying($stage, 3))->not->toContain($leaves)
        // The win against the one who left is a win in the table of the one who stayed.
        ->and($table[$stays]->wins)->toBeGreaterThanOrEqual(1);
});

it('treats a disqualified entrant like a withdrawn one: not paired, never given a bye', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [, $stage] = swissLateRunning(5);
    $field = array_map(strval(...), $stage->drawn_entrant_ids);

    swissLatePlayRound($this, $stage, 1, $admin);

    // The round-one bye (the lowest seed) is disqualified: four are left, an even field.
    swissLateRetire(DisqualifyEntrant::class, Entrant::withoutBrandScope()->findOrFail($field[4]));

    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    $round = swissLatePlaying($stage, 2);
    expect($round)->not->toContain($field[4])->toHaveCount(4);

    swissLatePlayRound($this, $stage, 2, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
    swissLatePlayRound($this, $stage, 3, $admin);

    $table = swissLateTable($stage->refresh());

    // Four players: round one's two games, then two rounds of two, and no bye wins at all.
    expect($table)->not->toHaveKey($field[4])->toHaveCount(4)
        ->and(array_sum(array_map(fn (Standing $row): int => $row->wins, $table)))->toBe(6);
});

// ---------------------------------------------------------------------------
// Late entry
// ---------------------------------------------------------------------------

it('lets a latecomer in from round two with no points for the missed round, pairs them, and counts it as missed, not as a bye', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [$competition, $stage] = swissLateRunning(8, ['late_entry_until_round' => 2, 'total_rounds' => 3]);

    swissLatePlayRound($this, $stage, 1, $admin);

    swissLateAdd($this, $competition, $admin, 'lena')->assertSessionHasNoErrors();
    swissLateAdd($this, $competition, $admin, 'lars')->assertSessionHasNoErrors();

    $stage->refresh();
    $late = array_keys($stage->entry_rounds);
    expect($late)->toHaveCount(2)
        ->and(array_values($stage->entry_rounds))->toBe([2, 2])
        ->and($stage->drawn_entrant_ids)->toHaveCount(10);

    // Missed round one: zero points, no win, no bye.
    $table = swissLateTable($stage);
    expect($table)->toHaveCount(10)
        ->and($table[$late[0]]->score)->toBe(0.0)
        ->and($table[$late[0]]->wins)->toBe(0);

    // From the next unpaired round: both are in round two's pairing.
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
    expect(swissLatePlaying($stage, 2))->toContain($late[0], $late[1])->toHaveCount(10);

    // The count of rounds stays what the stage was drawn for.
    expect(app(SwissRounds::class)->totalRounds($stage->refresh()))->toBe(3);

    // The desk shows them marked, with the round they joined.
    $this->actingAs($admin)->get(swissLateUrl('/competitions/'.$competition->getKey().'/desk'))
        ->assertOk()
        ->assertInertia(function ($page) use ($late): void {
            $rows = collect($page->toArray()['props']['desk']['standings'])->keyBy('entrantId');

            expect($rows[$late[0]]['joinedRound'])->toBe(2)
                ->and($rows[$late[1]]['joinedRound'])->toBe(2)
                ->and($rows->filter(fn (array $row): bool => $row['joinedRound'] === null))->toHaveCount(8);
        });
});

it('scores a latecomer\'s missed rounds at half a point each when the stage says so, in round two and in round three', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [$competition, $stage] = swissLateRunning(8, ['late_entry_until_round' => 3, 'missed_round_points' => 0.5, 'total_rounds' => 4]);

    swissLatePlayRound($this, $stage, 1, $admin);
    swissLateAdd($this, $competition, $admin, 'anna')->assertSessionHasNoErrors();

    $stage->refresh();
    $anna = array_key_first($stage->entry_rounds);
    expect($stage->entry_rounds[$anna])->toBe(2)
        ->and(swissLateTable($stage)[$anna]->score)->toBe(0.5)
        // The integer column cannot hold it; the exact score is beside it.
        ->and(swissLateTable($stage)[$anna]->points)->toBe(0)
        ->and(swissLateTable($stage)[$anna]->wins)->toBe(0);

    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
    expect(swissLatePlaying($stage, 2))->toContain($anna);
    swissLatePlayRound($this, $stage, 2, $admin);

    // Round three is the next to pair: the limit allows it, with two missed rounds.
    swissLateAdd($this, $competition, $admin, 'bernd')->assertSessionHasNoErrors();

    $stage->refresh();
    $bernd = array_key_last($stage->entry_rounds);
    expect($stage->entry_rounds[$bernd])->toBe(3)
        ->and(swissLateTable($stage)[$bernd]->score)->toBe(1.0);

    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
    expect(swissLatePlaying($stage, 3))->toContain($bernd);
});

it('refuses a late entry past the limit, with the reason, and writes nothing', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [$competition, $stage] = swissLateRunning(8, ['late_entry_until_round' => 2, 'total_rounds' => 4]);

    swissLatePlayRound($this, $stage, 1, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    $before = [Entrant::withoutBrandScope()->count(), DB::table('competition_teams')->count()];

    // Round two is paired: round three would be the earliest, past the limit of two.
    swissLateAdd($this, $competition, $admin, 'zoe')
        ->assertSessionHasErrors(['entrant' => 'Late entry ended with round 2; round 3 is the next to pair.']);

    expect([Entrant::withoutBrandScope()->count(), DB::table('competition_teams')->count()])->toBe($before)
        ->and($stage->refresh()->entry_rounds)->toBeNull()
        ->and($stage->drawn_entrant_ids)->toHaveCount(8);
});

it('refuses a late entry when the stage has not switched it on, into a team, and into a competition that is not Swiss', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();

    [$off] = swissLateRunning(4);
    [$teams] = swissLateRunning(4, ['late_entry_until_round' => 3], ['team_size' => 2]);

    $discipline = Discipline::factory()->teamSize(1)->create();
    [$bracket] = competitionFieldWithRosters(4, ['discipline_id' => $discipline->getKey()]);
    competitionGeneratedStage($bracket, 'single_elimination');
    $bracket->forceFill(['status' => CompetitionStatus::Running])->save();

    swissLateAdd($this, $off, $admin, 'olaf')->assertSessionHasErrors('entrant');
    swissLateAdd($this, $teams, $admin, 'tom')->assertSessionHasErrors('entrant');
    swissLateAdd($this, $bracket, $admin, 'bea')->assertSessionHasErrors('entrant');

    expect(Entrant::withoutBrandScope()->whereIn('competition_id', [$off->getKey(), $teams->getKey(), $bracket->getKey()])->count())->toBe(12);
});

it('offers "Add an entry" on a running competition only while a late entry is open', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [$competition, $stage] = swissLateRunning(4, ['late_entry_until_round' => 2, 'total_rounds' => 3]);
    $url = swissLateUrl('/competitions/'.$competition->getKey().'/entrants');

    $this->actingAs($admin)->get($url)->assertInertia(fn ($page) => $page->where('competition.lateEntryOpen', true));

    swissLatePlayRound($this, $stage, 1, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    $this->actingAs($admin)->get($url)->assertInertia(fn ($page) => $page->where('competition.lateEntryOpen', false));
});

it('takes a late entry once the Swiss stage is drawn but the competition not started yet, from round two (#797, D-CMP-73)', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [$competition, $stage] = swissLateRunning(4, ['late_entry_until_round' => 2, 'total_rounds' => 3, 'missed_round_points' => 0.5]);
    $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save();

    swissLateAdd($this, $competition, $admin, 'nora')->assertSessionHasNoErrors();

    $stage->refresh();
    $nora = array_key_first($stage->entry_rounds);

    expect($stage->entry_rounds)->toBe([$nora => 2])
        ->and($stage->drawn_entrant_ids)->toHaveCount(5)
        ->and(Entrant::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(5)
        ->and((float) swissLateTable($stage)[$nora]->score)->toBe(0.5);

    // Resetting the draw forgets the late entrants' rounds with the field.
    app(ResetStage::class)->handle($stage->refresh());
    expect($stage->refresh()->entry_rounds)->toBeNull()->and($stage->drawn_entrant_ids)->toBeNull();
});

it('keeps the old rule for a drawn stage without late entry, and names both ways out (#797)', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [$competition] = swissLateRunning(4);
    $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save();

    // Not Swiss: only the reset helps, as before. Built first: a request drops the brand context.
    $discipline = Discipline::factory()->teamSize(1)->create();
    [$bracket] = competitionFieldWithRosters(4, ['discipline_id' => $discipline->getKey()]);
    competitionGeneratedStage($bracket, 'single_elimination');
    $bracket->forceFill(['status' => CompetitionStatus::SignupClosed])->save();

    swissLateAdd($this, $competition, $admin, 'olga')
        ->assertSessionHasErrors(['entrant' => 'The bracket is already drawn, so no entry can be added. Reset the draw, or switch on "Late entry until round" on the Swiss stage.']);

    expect(Entrant::withoutBrandScope()->where('competition_id', $competition->getKey())->count())->toBe(4);

    swissLateAdd($this, $bracket, $admin, 'bea')
        ->assertSessionHasErrors(['entrant' => 'The bracket is already drawn, so no entry can be added. Reset the draw first.']);
});

it('explains on the Entrants page why late entry is closed instead of hiding the control (#797)', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();

    // The operator's staging case: 4 players and no round count give 2 rounds (D-CMP-67), limit 4.
    [$competition, $stage] = swissLateRunning(4, ['late_entry_until_round' => 4, 'allow_draws' => true]);
    [$off] = swissLateRunning(4);
    $off->forceFill(['status' => CompetitionStatus::SignupClosed])->save();
    $url = swissLateUrl('/competitions/'.$competition->getKey().'/entrants');

    $this->actingAs($admin)->get($url)->assertInertia(fn ($page) => $page
        ->where('competition.lateEntryOpen', true)->where('competition.lateEntryReason', null));

    swissLatePlayRound($this, $stage, 1, $admin);
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();

    $this->actingAs($admin)->get($url)->assertInertia(fn ($page) => $page
        ->where('competition.lateEntryOpen', false)
        ->where('competition.lateEntryReason', 'All rounds are paired; nobody can join any more.'));

    expect(app(SwissRounds::class)->progress($stage->refresh())->lateEntryReason)->toBe('All rounds are paired; nobody can join any more.');

    // Off, drawn and not started: the reason is there too.
    $this->actingAs($admin)->get(swissLateUrl('/competitions/'.$off->getKey().'/entrants'))->assertInertia(fn ($page) => $page
        ->where('competition.lateEntryOpen', false)
        ->where('competition.lateEntryReason', 'Late entry is not switched on for this stage. Set "Late entry until round" on the stage first.'));
});

it('tells the desk where late entry stands', function (): void {
    $this->withBrand();
    [, $stage] = swissLateRunning(4, ['late_entry_until_round' => 2, 'total_rounds' => 3]);

    $swiss = app(SwissRounds::class)->progress($stage);
    expect($swiss->lateEntryUntil)->toBe(2)->and($swiss->lateEntryOpen)->toBeTrue()->and($swiss->lateEntryNextRound)->toBe(2);

    [, $off] = swissLateRunning(4);
    expect(app(SwissRounds::class)->progress($off)->lateEntryUntil)->toBeNull()
        ->and(app(SwissRounds::class)->progress($off)->lateEntryOpen)->toBeFalse();
});

it('validates the late-entry settings, on the competition form and through the token API', function (array $settings, ?string $field): void {
    $this->withBrand();
    $validator = Validator::make(['stageSettings' => $settings], ['stageSettings' => ['nullable', 'array'], ...StageData::settingsRules('stageSettings')]);

    $field === null ? expect($validator->fails())->toBeFalse() : expect($validator->errors()->keys())->toBe(['stageSettings.'.$field]);
})->with([
    'late entry until 3, half a point' => [['late_entry_until_round' => 3, 'missed_round_points' => 0.5, 'allow_draws' => true], null],
    'late entry off, no points' => [['late_entry_until_round' => null, 'missed_round_points' => 0], null],
    'late entry until round 1' => [['late_entry_until_round' => 1], 'late_entry_until_round'],
    'a third of a point' => [['missed_round_points' => 0.3], 'missed_round_points'],
    'a whole point' => [['missed_round_points' => 1], 'missed_round_points'],
]);

// ---------------------------------------------------------------------------
// Draws
// ---------------------------------------------------------------------------

it('records a drawn game in a Swiss stage when the discipline and the stage both allow it: half a point each', function (): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [, $stage] = swissLateRunning(4, ['allow_draws' => true], ['allow_draws' => true]);

    swissLatePlayRound($this, $stage, 1, $admin, draw: true);

    $table = swissLateTable($stage);
    expect($table)->toHaveCount(4);

    foreach ($table as $row) {
        expect($row->draws)->toBe(1)->and($row->wins)->toBe(0)->and($row->score)->toBe(0.5)->and($row->points)->toBe(0);
    }

    // The next round pairs off the level table and plays on.
    swissLatePair($this, $stage, $admin)->assertSessionHasNoErrors();
    expect(swissLateRound($stage, 2))->toHaveCount(2);
});

it('refuses a draw while the stage or the discipline does not allow it', function (array $settings, array $discipline): void {
    $this->withBrand();
    $admin = swissLateAdmin();
    [, $stage] = swissLateRunning(4, $settings, $discipline);

    $match = swissLateRound($stage, 1)[0];

    $this->actingAs($admin)
        ->post(swissLateUrl('/competition-matches/'.$match->getKey().'/record'), ['scores' => [1 => 1, 2 => 1]])
        ->assertSessionHasErrors();

    expect($match->refresh()->state->value)->not->toBe('finished');
})->with([
    'stage setting off (the default)' => [[], ['allow_draws' => true]],
    'discipline off' => [['allow_draws' => true], ['allow_draws' => false]],
]);

// ---------------------------------------------------------------------------
// The calculator: ties, Buchholz, missed rounds
// ---------------------------------------------------------------------------

function swissLateCalc(array $outcomes, array $settings = [], array $ids = ['A', 'B', 'C', 'D', 'E']): array
{
    $entrants = array_map(fn (string $id, int $i): StandingsEntrant => new StandingsEntrant($id, $i + 1), $ids, array_keys($ids));
    $rows = [];

    foreach ((new SwissStandingsCalculator)->calculate($entrants, $outcomes, $settings) as $entry) {
        $rows[$entry->entrantId] = $entry;
    }

    return $rows;
}

function swissLateGame(int $round, string $winner, string $loser): MatchOutcome
{
    return new MatchOutcome(round: $round, sides: [new MatchSide($winner, 1), new MatchSide($loser, 0)], winnerEntrantId: $winner);
}

function swissLateBye(int $round, string $id): MatchOutcome
{
    return new MatchOutcome(round: $round, sides: [new MatchSide($id)], winnerEntrantId: $id);
}

it('ranks level scores by Buchholz and a missed round counts for the tiebreak like a bye', function (): void {
    // Round one: A beats B, C beats D. Round two: A beats C, E (joined in round two) beats B, D has the bye.
    $outcomes = [
        swissLateGame(1, 'A', 'B'), swissLateGame(1, 'C', 'D'),
        swissLateGame(2, 'A', 'C'), swissLateGame(2, 'E', 'B'), swissLateBye(2, 'D'),
    ];

    $half = swissLateCalc($outcomes, ['_entry_rounds' => ['E' => 2], 'missed_round_points' => 0.5]);

    // Scores: A 2, E 0.5 + 1, C 1, D 0 + bye 1, B 0.
    $scores = array_map(fn ($e): float => $e->score, $half);
    ksort($scores);
    expect($scores)->toBe(['A' => 2.0, 'B' => 0.0, 'C' => 1.0, 'D' => 1.0, 'E' => 1.5]);
    // Buchholz: C faced D (1) and A (2) = 3; D faced C (1) and has a bye worth its own 1 = 2; E faced B (0) and has a missed round worth its own 1.5.
    expect($half['C']->tiebreaker)->toBe(3.0)->and($half['D']->tiebreaker)->toBe(2.0)->and($half['E']->tiebreaker)->toBe(1.5)
        ->and([$half['A']->placement, $half['E']->placement, $half['C']->placement, $half['D']->placement, $half['B']->placement])->toBe([1, 2, 3, 4, 5]);

    // A late entrant's missed round is not a win and not a played game.
    expect($half['E']->wins)->toBe(1)->and($half['E']->losses)->toBe(0)->and($half['E']->draws)->toBe(0);

    // With no points for it, E (1.0) falls level with C and D on score and below them on Buchholz (1.0 against 3 and 2).
    $none = swissLateCalc($outcomes, ['_entry_rounds' => ['E' => 2], 'missed_round_points' => 0]);
    expect($none['E']->score)->toBe(1.0)->and($none['E']->tiebreaker)->toBe(1.0)
        ->and([$none['A']->placement, $none['C']->placement, $none['D']->placement, $none['E']->placement, $none['B']->placement])->toBe([1, 2, 3, 4, 5]);
});

it('shares a placement on level score and level Buchholz and skips the places they use up', function (): void {
    // Two games, a draw: A-B draw, C-D draw. Everybody on half a point, Buchholz 0.5 each: one shared first place.
    $draw = fn (int $round, string $a, string $b): MatchOutcome => new MatchOutcome(round: $round, sides: [new MatchSide($a, 1), new MatchSide($b, 1)]);

    $rows = swissLateCalc([$draw(1, 'A', 'B'), $draw(1, 'C', 'D')], [], ['A', 'B', 'C', 'D']);

    expect(array_unique(array_map(fn ($e): int => $e->placement, $rows)))->toBe(['A' => 1])
        ->and($rows['A']->score)->toBe(0.5)->and($rows['A']->draws)->toBe(1)->and($rows['A']->points)->toBe(0);

    // Round two: A beats C, B beats D. A and B on 1.5, C and D on 0.5. Each met a half-point entrant and the other on 1.5.
    $rows = swissLateCalc([$draw(1, 'A', 'B'), $draw(1, 'C', 'D'), swissLateGame(2, 'A', 'C'), swissLateGame(2, 'B', 'D')], [], ['A', 'B', 'C', 'D']);

    expect($rows['A']->score)->toBe(1.5)->and($rows['B']->score)->toBe(1.5)
        ->and($rows['A']->tiebreaker)->toBe(2.0)->and($rows['B']->tiebreaker)->toBe(2.0)
        ->and($rows['A']->placement)->toBe(1)->and($rows['B']->placement)->toBe(1)
        ->and($rows['C']->placement)->toBe(3);
});

it('keeps a retired entrant out of the table but their games count for the entrants who remain', function (): void {
    // C left after losing to A; only A, B, D are ranked.
    $rows = swissLateCalc(
        [swissLateGame(1, 'A', 'C'), swissLateGame(1, 'B', 'D')],
        [],
        ['A', 'B', 'D'],
    );

    expect($rows)->not->toHaveKey('C')->and($rows['A']->wins)->toBe(1)->and($rows['A']->score)->toBe(1.0)
        // A's Buchholz sums C's real score (0).
        ->and($rows['A']->tiebreaker)->toBe(0.0);
});

it('does not credit byes to a retired entrant when the standings are read off the draw', function (): void {
    $this->withBrand();
    [, $stage] = swissLateRunning(5);
    $field = array_map(strval(...), $stage->drawn_entrant_ids);

    // The round-one bye (lowest seed) leaves before round one is even played out.
    $entrant = Entrant::withoutBrandScope()->findOrFail($field[4]);
    $entrant->forceFill(['state' => 'withdrawn'])->save();

    $outcomes = app(CalculateStandings::class)->outcomes($stage);

    expect(array_filter($outcomes, fn (MatchOutcome $o): bool => ! $o->isHeadToHead()))->toBe([]);
});
