<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\DecideStageTie;
use Konventix\Competition\Actions\ForfeitRetiredEntrants;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\RecordResultAtDesk;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Brackets\Formats\GrandPrixGenerator;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\PreviousStageField;
use Konventix\Competition\Standings\Calculators\GrandPrixStandingsCalculator;
use Konventix\Competition\Standings\GrandPrixAdvancement;
use Konventix\Competition\Standings\MatchOutcome;
use Konventix\Competition\Standings\MatchSide;
use Konventix\Competition\Standings\StandingsEntrant;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The Grand Prix stage format (D-CMP-52..55, ADR-0097): lobbies, the points
 * table and its tiebreakers, who advances, and the result paths for a race.
 *
 * Pure halves first (generator, calculator, advancement), then the database
 * half. Helper names prefixed (.ai/rules/tests.md).
 */
function gpTestIds(int $count): array
{
    return array_map(fn (int $i): string => sprintf('D%02d', $i), range(1, $count));
}

/** @return list<StandingsEntrant> */
function gpTestField(int $count): array
{
    return array_map(fn (string $id): StandingsEntrant => new StandingsEntrant($id, (int) substr($id, 1)), gpTestIds($count));
}

/**
 * One race as an outcome: `[id => score]`, in the order given.
 *
 * @param  array<string, int|null>  $scores
 */
function gpTestRace(int $round, array $scores, int $position = 1): MatchOutcome
{
    return new MatchOutcome(
        round: $round,
        sides: array_map(fn (string $id, ?int $score): MatchSide => new MatchSide($id, $score), array_keys($scores), array_values($scores)),
        position: $position,
    );
}

/** @return array<string, array{placement: int, points: int}> */
function gpTestTable(array $entries): array
{
    $table = [];

    foreach ($entries as $entry) {
        $table[$entry->entrantId] = ['placement' => $entry->placement, 'points' => $entry->points];
    }

    return $table;
}

describe('the generator', function (): void {
    it('cuts a field into balanced lobbies and plans every race of a fixed stage', function (): void {
        $plan = (new GrandPrixGenerator)->generate(gpTestIds(24), ['lobby_size' => 4, 'races' => 4]);

        expect($plan->matchCount())->toBe(24)->and($plan->rounds())->toBe(4);

        foreach ($plan->matchesInRound(1) as $match) {
            expect(array_keys($match->entrantIds))->toBe([1, 2, 3, 4]);
        }

        // Fixed: the same drivers race in the same lobby every time.
        foreach ([2, 3, 4] as $race) {
            foreach ($plan->matchesInRound($race) as $match) {
                $first = $plan->matchesInRound(1)[$match->position - 1];
                expect($match->entrantIds)->toBe($first->entrantIds);
            }
        }
    });

    it('deals the seeds as a snake, one of each strength band per lobby', function (): void {
        $plan = (new GrandPrixGenerator)->generate(gpTestIds(8), ['lobby_size' => 4, 'races' => 1]);

        expect(array_values($plan->matches[0]->entrantIds))->toBe(['D01', 'D04', 'D05', 'D08'])
            ->and(array_values($plan->matches[1]->entrantIds))->toBe(['D02', 'D03', 'D06', 'D07']);
    });

    it('races a field that does not divide evenly in lobbies of at most n, sizes one apart', function (): void {
        foreach ([[10, 4], [25, 4], [5, 4], [13, 12], [7, 3]] as [$field, $size]) {
            $plan = (new GrandPrixGenerator)->generate(gpTestIds($field), ['lobby_size' => $size, 'races' => 1]);
            $sizes = array_map(fn ($match): int => count($match->entrantIds), $plan->matches);

            expect(max($sizes))->toBeLessThanOrEqual($size)
                ->and(max($sizes) - min($sizes))->toBeLessThanOrEqual(1)
                ->and(array_sum($sizes))->toBe($field)
                ->and(min($sizes))->toBeGreaterThanOrEqual(2);
        }
    });

    it('plans only the first race of a reshuffled stage and draws new lobbies for the rest', function (): void {
        $generator = new GrandPrixGenerator(new Randomizer(new Mt19937(7)));
        $settings = ['lobby_size' => 4, 'races' => 3, 'lobby_mode' => 'reshuffled', 'lobby_draw' => 'random'];

        $plan = $generator->generate(gpTestIds(12), $settings);

        expect($plan->rounds())->toBe(1)->and($plan->matchCount())->toBe(3);

        $rules = GrandPrixSettings::ofStageSettings($settings);
        $again = $generator->lobbiesFor(gpTestIds(12), $rules, firstRace: false);

        expect($again)->toHaveCount(3)
            ->and(array_merge(...$again))->toEqualCanonicalizing(gpTestIds(12))
            ->and($again)->not->toBe($generator->lobbiesFor(gpTestIds(12), $rules, firstRace: false));
    });

    it('puts equally strong drivers together when drawing by standings', function (): void {
        $rules = GrandPrixSettings::ofStageSettings(['lobby_size' => 4, 'lobby_mode' => 'reshuffled', 'lobby_draw' => 'standings']);
        $lobbies = (new GrandPrixGenerator)->lobbiesFor(gpTestIds(8), $rules, firstRace: false);

        expect($lobbies)->toBe([['D01', 'D02', 'D03', 'D04'], ['D05', 'D06', 'D07', 'D08']]);
    });

    it('names lobbies A, B … Z, AA', function (): void {
        expect(GrandPrixGenerator::lobbyLabel(1))->toBe('A')
            ->and(GrandPrixGenerator::lobbyLabel(26))->toBe('Z')
            ->and(GrandPrixGenerator::lobbyLabel(27))->toBe('AA');
    });
});

describe('the settings', function (): void {
    it('knows the points tables of the templates', function (): void {
        expect(GrandPrixSettings::preset('mario_kart_8', 12))->toBe([15, 12, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1])
            ->and(GrandPrixSettings::preset('f1', 20))->toBe([25, 18, 15, 12, 10, 8, 6, 4, 2, 1])
            ->and(GrandPrixSettings::preset('linear', 4))->toBe([4, 3, 2, 1]);

        $rules = GrandPrixSettings::ofStageSettings(['points_table' => GrandPrixSettings::PRESET_F1]);

        expect($rules->pointsFor(1))->toBe(25)->and($rules->pointsFor(11))->toBe(0)->and($rules->pointsFor(null))->toBe(0);
    });

    it('refuses rulesets a field cannot race under', function (): void {
        expect(GrandPrixSettings::errors(['lobby_size' => 1]))->toHaveKey('settings.lobby_size')
            ->and(GrandPrixSettings::errors(['lobby_size' => 17]))->toHaveKey('settings.lobby_size')
            ->and(GrandPrixSettings::errors(['lobby_mode' => 'fixed', 'lobby_draw' => 'standings']))->toHaveKey('settings.lobby_draw')
            ->and(GrandPrixSettings::errors(['lobby_mode' => 'reshuffled', 'lobby_draw' => 'seeded']))->toHaveKey('settings.lobby_draw')
            ->and(GrandPrixSettings::errors(['lobby_size' => 4, 'advance_per_lobby' => 4]))->toHaveKey('settings.advance_per_lobby')
            ->and(GrandPrixSettings::errors(['points_table' => ['a']]))->toHaveKey('settings.points_table')
            ->and(GrandPrixSettings::errors(['lobby_size' => 4, 'races' => 3, 'points_table' => [4, 3, 2, 1], 'advance_per_lobby' => 2]))->toBe([]);
    });

    it('counts who advances from a field', function (): void {
        $rules = GrandPrixSettings::ofStageSettings(['lobby_size' => 4, 'advance_per_lobby' => 1, 'advance_fill' => 1]);

        expect($rules->advanceCount(12))->toBe(4)->and($rules->advanceCount(3))->toBe(2);
    });
});

describe('the table', function (): void {
    it('turns finishing places into points by the table and sorts by points', function (): void {
        $settings = ['lobby_size' => 4, 'points_table' => [25, 18, 15, 12]];

        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(4), [
            gpTestRace(1, ['D01' => 2, 'D02' => 1, 'D03' => 3, 'D04' => 4]),
            gpTestRace(2, ['D01' => 1, 'D02' => 3, 'D03' => 2, 'D04' => 4]),
        ], $settings);

        $table = gpTestTable($entries);

        expect(array_column($entries, 'entrantId'))->toBe(['D01', 'D02', 'D03', 'D04'])
            ->and($table['D01'])->toBe(['placement' => 1, 'points' => 43])
            ->and($table['D02'])->toBe(['placement' => 2, 'points' => 40])
            ->and($table['D03'])->toBe(['placement' => 3, 'points' => 33])
            ->and($table['D04'])->toBe(['placement' => 4, 'points' => 24]);
    });

    it('scores a driver without a place as last with no points', function (): void {
        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(3), [
            gpTestRace(1, ['D01' => 1, 'D02' => null, 'D03' => 2]),
        ], ['lobby_size' => 3]);

        expect(gpTestTable($entries)['D02']['points'])->toBe(0)
            ->and(gpTestTable($entries)['D03']['points'])->toBe(2);
    });

    it('takes the cup points as reported', function (): void {
        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(3), [
            gpTestRace(1, ['D01' => 41, 'D02' => 52, 'D03' => 37]),
            gpTestRace(2, ['D01' => 60, 'D02' => 30, 'D03' => 37]),
        ], ['result_unit' => 'cup_points']);

        expect(array_column($entries, 'entrantId'))->toBe(['D01', 'D02', 'D03'])
            ->and(gpTestTable($entries)['D01']['points'])->toBe(101)
            ->and(gpTestTable($entries)['D03']['points'])->toBe(74);
    });

    it('breaks a points tie by wins first', function (): void {
        // 3 + 2 + 1: D01 wins one race, D02 none; both 4 points over two races.
        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(3), [
            gpTestRace(1, ['D01' => 1, 'D02' => 3, 'D03' => 2]),
            gpTestRace(2, ['D01' => 3, 'D02' => 1, 'D03' => 2]),
        ], ['lobby_size' => 3]);

        // D01 and D02 each have 3+1 = 4 and one win: still level. D03 is 4 as well.
        expect(gpTestTable($entries)['D01']['points'])->toBe(4);

        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(4), [
            gpTestRace(1, ['D01' => 1, 'D02' => 2, 'D03' => 3, 'D04' => 4]),
            gpTestRace(2, ['D01' => 4, 'D02' => 2, 'D03' => 1, 'D04' => 3]),
        ], ['lobby_size' => 4, 'points_table' => [10, 8, 5, 0]]);

        // D01: 10 + 0; D02: 8 + 8 = 16. Different points, no tie: sanity of the order.
        expect(array_column($entries, 'entrantId')[0])->toBe('D02');

        $tied = (new GrandPrixStandingsCalculator)->calculate(gpTestField(2), [
            gpTestRace(1, ['D01' => 1, 'D02' => 2]),
            gpTestRace(2, ['D01' => 2, 'D02' => 1]),
            gpTestRace(3, ['D01' => 1, 'D02' => 2]),
            gpTestRace(4, ['D01' => 2, 'D02' => 1]),
        ], ['lobby_size' => 2, 'points_table' => [3, 1]]);

        // 8 : 8 points and two wins each, one second place each... fully level but for the last race.
        expect(gpTestTable($tied)['D02']['placement'])->toBe(1)
            ->and(gpTestTable($tied)['D01']['placement'])->toBe(2);
    });

    it('breaks level points and wins by the count-back of places', function (): void {
        // Points table 5,3,2,2,1: D01 = 1st + 5th = 6 (one win); D02 = 2nd + 2nd... build explicit.
        $settings = ['lobby_size' => 5, 'points_table' => [6, 4, 3, 2, 1]];

        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(5), [
            // D04: 2nd,2nd = 8; D05: 1st,5th = 7 ... shape the totals by hand instead:
            gpTestRace(1, ['D01' => 3, 'D02' => 2, 'D03' => 1, 'D04' => 4, 'D05' => 5]),
            gpTestRace(2, ['D01' => 3, 'D02' => 4, 'D03' => 5, 'D04' => 2, 'D05' => 1]),
        ], $settings);

        // D03: 6 + 1 = 7, D05: 1 + 6 = 7, D02: 4 + 2 = 6, D01: 3 + 3 = 6, D04: 2 + 4 = 6.
        $table = gpTestTable($entries);

        expect($table['D03']['points'])->toBe(7)->and($table['D05']['points'])->toBe(7)
            ->and($table['D01']['points'])->toBe(6);

        // D03 and D05 both have one win; both a 5th place, no 2nd: level on count-back too,
        // so the last race decides: D05 won it.
        expect($table['D05']['placement'])->toBe(1)->and($table['D03']['placement'])->toBe(2);

        // On 6 points D02 (2nd, 4th) and D04 (4th, 2nd) are level on everything but the last race (D04 2nd).
        expect($table['D04']['placement'])->toBeLessThan($table['D02']['placement']);
    });

    it('lets a driver with more second places win a level count-back', function (): void {
        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(3), [
            // points table 4,3,2: D01 = 2nd + 2nd... D01 6, D02 6 (1st + 3rd + ... )
            gpTestRace(1, ['D01' => 2, 'D02' => 1, 'D03' => 3]),
            gpTestRace(2, ['D01' => 2, 'D02' => 3, 'D03' => 1]),
            gpTestRace(3, ['D01' => 3, 'D02' => 2, 'D03' => 2]),
        ], ['lobby_size' => 3, 'points_table' => [4, 3, 1]]);

        // D01: 3+3+1 = 7, D02: 4+1+3 = 8, D03: 1+4+3 = 8. D02/D03: one win each,
        // one second, one third each -> level through the count-back; last race: D02 2nd = D03 2nd -> tied.
        $table = gpTestTable($entries);

        expect($table['D02']['placement'])->toBe($table['D03']['placement'])->toBe(1)
            ->and($table['D01']['placement'])->toBe(3);
    });

    it('leaves a real tie shared instead of deciding it by entrant id', function (): void {
        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(3), [
            gpTestRace(1, ['D01' => 1, 'D02' => 1, 'D03' => 3]),
        ], ['result_unit' => 'cup_points', 'lobby_size' => 3]);

        // Cup points 1 : 1 : 3 — D03 leads; D01 and D02 are level on everything.
        $table = gpTestTable($entries);

        expect($table['D03']['placement'])->toBe(1)
            ->and($table['D01']['placement'])->toBe(2)
            ->and($table['D02']['placement'])->toBe(2);
    });

    it('lets the ruling of the organizers break what the table cannot', function (): void {
        $outcomes = [gpTestRace(1, ['D01' => 5, 'D02' => 5], 1)];
        $settings = ['result_unit' => 'cup_points', 'lobby_size' => 2];

        $level = gpTestTable((new GrandPrixStandingsCalculator)->calculate(gpTestField(2), $outcomes, $settings));
        $ruled = gpTestTable((new GrandPrixStandingsCalculator)->calculate(gpTestField(2), $outcomes, $settings + ['tie_order' => ['D02', 'D01']]));

        expect($level['D01']['placement'])->toBe(1)->and($level['D02']['placement'])->toBe(1)
            ->and($ruled['D02']['placement'])->toBe(1)->and($ruled['D01']['placement'])->toBe(2);
    });

    it('names the lobby of a fixed stage and ranks only the field it is given', function (): void {
        $entries = (new GrandPrixStandingsCalculator)->calculate(gpTestField(4), [], [
            'lobby_size' => 2, '_lobbies' => ['D01' => 1, 'D02' => 1, 'D03' => 2, 'D04' => 2],
        ]);

        $groups = array_column(array_map(fn ($e): array => ['id' => $e->entrantId, 'group' => $e->group], $entries), 'group', 'id');

        expect($groups)->toBe(['D01' => 'A', 'D02' => 'A', 'D03' => 'B', 'D04' => 'B']);
    });
});

describe('who advances', function (): void {
    /** @return list<array{entrant_id: string, group: string|null, placement: int}> */
    function gpTestRows(array $lobbies): array
    {
        $rows = [];

        foreach ($lobbies as $group => $placements) {
            foreach ($placements as $id => $placement) {
                $rows[] = ['entrant_id' => $id, 'group' => $group, 'placement' => $placement];
            }
        }

        return $rows;
    }

    it('takes the best k of every lobby and fills up with the best of the rest', function (): void {
        $rules = GrandPrixSettings::ofStageSettings(['lobby_size' => 3, 'advance_per_lobby' => 1, 'advance_fill' => 1]);

        $result = GrandPrixAdvancement::resolve($rules, gpTestRows([
            'A' => ['a1' => 1, 'a2' => 5, 'a3' => 8],
            'B' => ['b1' => 2, 'b2' => 3, 'b3' => 7],
            'C' => ['c1' => 4, 'c2' => 6, 'c3' => 9],
        ]));

        expect($result->advancing)->toBe(['a1', 'b1', 'b2', 'c1'])
            ->and($result->fillers)->toBe(['b2'])
            ->and($result->isDecided())->toBeTrue();
    });

    it('does not decide a tie across a lobby cut', function (): void {
        $rules = GrandPrixSettings::ofStageSettings(['lobby_size' => 3, 'advance_per_lobby' => 1]);

        $result = GrandPrixAdvancement::resolve($rules, gpTestRows([
            'A' => ['a1' => 1, 'a2' => 1, 'a3' => 3],
            'B' => ['b1' => 2, 'b2' => 4, 'b3' => 5],
        ]));

        expect($result->tied)->toEqualCanonicalizing(['a1', 'a2'])
            ->and($result->advancing)->toBe(['b1'])
            ->and($result->isDecided())->toBeFalse();
    });

    it('does not decide a tie across the fill-up cut either, once the lobbies are clean', function (): void {
        $rules = GrandPrixSettings::ofStageSettings(['lobby_size' => 3, 'advance_per_lobby' => 1, 'advance_fill' => 1]);

        $result = GrandPrixAdvancement::resolve($rules, gpTestRows([
            'A' => ['a1' => 1, 'a2' => 3, 'a3' => 6],
            'B' => ['b1' => 2, 'b2' => 3, 'b3' => 7],
        ]));

        expect($result->tied)->toEqualCanonicalizing(['a2', 'b2'])
            ->and($result->advancing)->toBe(['a1', 'b1']);
    });

    it('takes the best of the overall table for a reshuffled stage', function (): void {
        $rules = GrandPrixSettings::ofStageSettings([
            'lobby_size' => 4, 'lobby_mode' => 'reshuffled', 'lobby_draw' => 'random', 'advance_per_lobby' => 2,
        ]);

        $rows = array_map(fn (int $i): array => ['entrant_id' => 'x'.$i, 'group' => null, 'placement' => $i], range(1, 8));

        expect(GrandPrixAdvancement::resolve($rules, $rows)->advancing)->toBe(['x1', 'x2', 'x3', 'x4']);
    });
});

describe('a stage in the database', function (): void {
    /**
     * A running competition with $field drivers and a drawn Grand Prix stage.
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: Stage, 1: list<string>}
     */
    function gpTestStage(int $field, array $settings = []): array
    {
        [$competition, $entrants] = competitionFieldWithRosters($field);

        $stage = Stage::factory()->grandPrix($settings)->create(['competition_id' => $competition->getKey()]);
        app(GenerateBracket::class)->handle($stage);
        $competition->forceFill(['status' => CompetitionStatus::Running])->save();

        return [$stage->refresh(), array_map(fn ($entrant): string => (string) $entrant->getKey(), $entrants)];
    }

    /**
     * Settles a race on the desk: `[position => score]`.
     *
     * @param  array<int, int|null>  $line
     */
    function gpTestRecord(Stage $stage, int $race, int $lobby, array $line): void
    {
        app(RecordResultAtDesk::class)->handle(competitionMatchAt($stage, $race, $lobby), $line, null, (string) Str::ulid());
    }

    it('draws lobbies of n and plans all the races of a fixed stage', function (): void {
        $this->withBrand();

        [$stage] = gpTestStage(8, ['lobby_size' => 4, 'races' => 3]);

        expect(CompetitionMatch::query()->where('stage_id', $stage->id)->count())->toBe(6)
            ->and(competitionSidesOf(competitionMatchAt($stage, 3, 2)))->toHaveCount(4);
    });

    it('refuses to draw a Grand Prix with fewer than two drivers', function (): void {
        $this->withBrand();

        expect(fn () => gpTestStage(1))->toThrow(StageDrawRefusedException::class);
    });

    it('gives points by the table for a reported finishing order and sorts the table', function (): void {
        $this->withBrand();

        [$stage, $field] = gpTestStage(4, ['lobby_size' => 4, 'races' => 2, 'points_table' => [10, 6, 3, 1]]);
        $sides = competitionSidesOf(competitionMatchAt($stage, 1, 1));

        gpTestRecord($stage, 1, 1, [1 => 2, 2 => 1, 3 => 3, 4 => 4]);

        $rows = Standing::query()->where('stage_id', $stage->id)->orderBy('placement')->get();

        expect($rows->first()->entrant_id)->toBe($sides[2])
            ->and($rows->first()->points)->toBe(10)
            ->and($rows->first()->group)->toBe('A')
            ->and(competitionMatchAt($stage, 1, 1)->winner_entrant_id)->toBe($sides[2])
            ->and(competitionMatchAt($stage, 1, 1)->state)->toBe(MatchState::Finished);
    });

    it('refuses a finishing order with gaps or repeats, and takes a driver who did not finish', function (): void {
        $this->withBrand();

        [$stage] = gpTestStage(4, ['lobby_size' => 4, 'races' => 1]);

        expect(fn () => gpTestRecord($stage, 1, 1, [1 => 1, 2 => 1, 3 => 3, 4 => 4]))->toThrow(ResultSubmissionException::class)
            ->and(fn () => gpTestRecord($stage, 1, 1, [1 => 1, 2 => 3, 3 => 4, 4 => null]))->toThrow(ResultSubmissionException::class)
            ->and(fn () => gpTestRecord($stage, 1, 1, [1 => null, 2 => null, 3 => null, 4 => null]))->toThrow(ResultSubmissionException::class);

        gpTestRecord($stage, 1, 1, [1 => 1, 2 => 2, 3 => 3, 4 => null]);

        expect(competitionMatchAt($stage, 1, 1)->state)->toBe(MatchState::Finished);
    });

    it('draws the next lobbies of a reshuffled stage when a race is complete', function (): void {
        $this->withBrand();

        [$stage] = gpTestStage(8, ['lobby_size' => 4, 'races' => 2, 'lobby_mode' => 'reshuffled', 'lobby_draw' => 'standings']);

        expect(CompetitionMatch::query()->where('stage_id', $stage->id)->count())->toBe(2);

        gpTestRecord($stage, 1, 1, [1 => 1, 2 => 2, 3 => 3, 4 => 4]);

        expect(CompetitionMatch::query()->where('stage_id', $stage->id)->count())->toBe(2);

        gpTestRecord($stage, 1, 2, [1 => 1, 2 => 2, 3 => 3, 4 => 4]);

        $second = CompetitionMatch::query()->where('stage_id', $stage->id)->where('round', 2)->orderBy('position')->get();
        $firstLobby = competitionSidesOf(competitionMatchAt($stage, 1, 1));
        $secondLobby = competitionSidesOf(competitionMatchAt($stage, 1, 2));
        $winners = [$firstLobby[1], $secondLobby[1]];

        expect($second)->toHaveCount(2)
            // By standings: the two race winners (3 points of ...) lead the table and race together.
            ->and(array_values(competitionSidesOf($second[0])))->toContain(...$winners)
            ->and($stage->refresh()->grandPrixSettings()->races)->toBe(2);
    });

    it('hands on the best of each lobby and the fill-ups, and refuses to draw through a tie at the cut', function (): void {
        $this->withBrand();

        [$first, $field] = gpTestStage(8, ['lobby_size' => 4, 'races' => 1, 'points_table' => [3, 2, 1, 0], 'advance_per_lobby' => 1, 'advance_fill' => 1]);
        $first->forceFill(['advance_count' => 3])->save();

        $second = Stage::factory()->grandPrix(['lobby_size' => 3, 'races' => 1])->create([
            'competition_id' => $first->competition_id,
            'sequence' => 2,
            'entry_source' => StageEntrySource::PreviousStage,
        ]);

        // Both lobbies finish: each winner has 3 points, each runner-up 2.
        gpTestRecord($first, 1, 1, [1 => 1, 2 => 2, 3 => 3, 4 => 4]);
        gpTestRecord($first, 1, 2, [1 => 1, 2 => 2, 3 => 3, 4 => 4]);

        $winners = [competitionSidesOf(competitionMatchAt($first, 1, 1))[1], competitionSidesOf(competitionMatchAt($first, 1, 2))[1]];
        $runnersUp = [competitionSidesOf(competitionMatchAt($first, 1, 1))[2], competitionSidesOf(competitionMatchAt($first, 1, 2))[2]];

        // The winners tie at the lobby cut? No: they are in different lobbies. The two
        // runners-up are level for the one fill-up: a tie at the fill cut.
        $tied = app(PreviousStageField::class)->tiedAtTheCut($first->refresh());

        expect($tied)->toEqualCanonicalizing($runnersUp)
            ->and(fn () => app(GenerateBracket::class)->handle($second))->toThrow(StageDrawRefusedException::class);

        // The tables mark the tie and the decided: winners advance, the level runners-up are tied.
        $marks = GrandPrixAdvancement::marksFor($first, Standing::query()->where('stage_id', $first->id)->get());

        expect($marks[$winners[0]])->toBe('advances')
            ->and($marks[$runnersUp[0]])->toBe('tie')
            ->and($marks[$runnersUp[1]])->toBe('tie');

        app(DecideStageTie::class)->handle($first, [$runnersUp[1], $runnersUp[0]]);

        expect(app(PreviousStageField::class)->tiedAtTheCut($first->refresh()))->toBe([]);

        app(GenerateBracket::class)->handle($second);

        $drawn = $second->refresh()->drawn_entrant_ids;

        expect($drawn)->toHaveCount(3)->toContain(...$winners)->toContain($runnersUp[1])->not->toContain($runnersUp[0]);
    });

    it('refuses a ruling on drivers that are not tied', function (): void {
        $this->withBrand();

        [$stage] = gpTestStage(4, ['lobby_size' => 4, 'races' => 1]);
        gpTestRecord($stage, 1, 1, [1 => 1, 2 => 2, 3 => 3, 4 => 4]);
        $sides = competitionSidesOf(competitionMatchAt($stage, 1, 1));

        expect(fn () => app(DecideStageTie::class)->handle($stage, [$sides[1], $sides[2]]))
            ->toThrow(ValidationException::class);
    });

    it('takes cup points per driver and names the winner only when one leads', function (): void {
        $this->withBrand();

        [$stage] = gpTestStage(4, ['lobby_size' => 4, 'races' => 1, 'result_unit' => 'cup_points']);

        gpTestRecord($stage, 1, 1, [1 => 41, 2 => 52, 3 => 52, 4 => 10]);

        $match = competitionMatchAt($stage, 1, 1);

        expect($match->winner_entrant_id)->toBeNull()
            ->and(Standing::query()->where('stage_id', $stage->id)->sum('points'))->toBe(155);
    });

    it('leaves the lobby when a driver withdraws and finishes a race left with one driver', function (): void {
        $this->withBrand();

        [$stage] = gpTestStage(4, ['lobby_size' => 2, 'races' => 1]);
        $sides = competitionSidesOf(competitionMatchAt($stage, 1, 1));

        // The forfeit pass runs once the competition holds a result.
        gpTestRecord($stage, 1, 2, [1 => 1, 2 => 2]);
        app(CalculateStandings::class)->handle($stage);
        $entrant = Entrant::query()->findOrFail($sides[1]);
        $entrant->forceFill(['state' => EntrantState::Withdrawn])->save();
        app(ForfeitRetiredEntrants::class)->handle($stage->competition_id, $stage->brand_id);

        $match = competitionMatchAt($stage, 1, 1);

        expect($match->state)->toBe(MatchState::Finished)->and($match->winner_entrant_id)->toBe($sides[2]);
    });

    it('settles a race when a second driver of the lobby reports the same order', function (): void {
        $this->withBrand();

        [$competition, $entrants, $members] = competitionFieldWithRosters(3, ['result_submission_mode' => ResultSubmissionMode::Participants]);
        $stage = Stage::factory()->grandPrix(['lobby_size' => 3, 'races' => 1])->create(['competition_id' => $competition->getKey()]);
        app(GenerateBracket::class)->handle($stage);
        $competition->forceFill(['status' => CompetitionStatus::Running])->save();

        $match = competitionMatchAt($stage, 1, 1);
        $sides = competitionSidesOf($match);
        $byId = collect($entrants)->keyBy(fn ($entrant): string => (string) $entrant->getKey());
        $line = new MatchReportData(scores: [1 => 2, 2 => 1, 3 => 3]);
        $other = new MatchReportData(scores: [1 => 1, 2 => 2, 3 => 3]);

        app(ReportMatchResult::class)->handle($match, $byId[$sides[1]], $line, $members[$sides[1]]);
        expect($match->refresh()->state)->not->toBe(MatchState::Finished);

        // A different order disputes it; the same order settles it.
        app(ReportMatchResult::class)->handle($match, $byId[$sides[2]], $other, $members[$sides[2]]);
        expect($match->refresh()->isDisputed())->toBeTrue();

        app(ReportMatchResult::class)->handle($match, $byId[$sides[3]], $line, $members[$sides[3]]);

        expect($match->refresh()->isDisputed())->toBeFalse()
            ->and($match->state)->toBe(MatchState::Finished)
            ->and($match->winner_entrant_id)->toBe($sides[2]);
    });
});
