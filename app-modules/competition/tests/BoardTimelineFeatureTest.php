<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\StartMatch;
use Konventix\Competition\Board\CompetitionTimeline;
use Konventix\Competition\Board\Loading\StageInputsLoader;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Stage;

/*
 * Final review, I6: the data path for a drawn stage with live matches —
 * `StageInputsLoader::inputsFor()` building facts and shapes from real
 * rows, through `CompetitionTimeline::for()` — was never exercised end to
 * end. `CompetitionEndProjectedTest.php` covers only undrawn competitions;
 * `BoardEstimationTest.php` and `BoardReconciliationTest.php` feed the pure
 * calculators hand-made shapes and facts.
 */

it('projects a drawn stage with live matches from real rows, loader through timeline', function (): void {
    $this->withBrand();

    $t = CarbonImmutable::parse('2026-11-20 18:00:00', 'UTC');

    [$competition] = competitionFieldWithRosters(8, [
        'status' => CompetitionStatus::Running,
        'starts_at' => $t->subHour(),
        'max_entrants' => null,
    ]);
    $stage = competitionGeneratedStage($competition);
    app(EnsureStagePlan::class)->handle($stage);

    $first = competitionMatchAt($stage, 1, 1);
    $second = competitionMatchAt($stage, 1, 2);

    app(StartMatch::class)->handle($first, at: $t);
    app(StartMatch::class)->handle($second, at: $t);

    [$a, $b] = array_values(competitionSidesOf($first));
    app(RecordMatchResult::class)->handle($first->fresh(), [$a => 2, $b => 0], $a);

    $now = $t->addMinutes(30);
    $result = app(CompetitionTimeline::class)->for($competition, $now);

    // Round one is not finished — the second match is still live — so it is
    // the current wave: its actual start is the earliest `started_at` among
    // its facts, and its projected end has not slipped behind `now`.
    $round = $result->stages[0]->rounds[0];

    expect($round->estimate->shape->key)->toBe('|1')
        ->and($round->actualStartsAt?->equalTo($t))->toBeTrue()
        ->and($round->current)->toBeTrue()
        ->and($result->stages[0]->projectedEndsAt->greaterThanOrEqualTo($now))->toBeTrue();
});

it('keys a drawn group stage\'s facts to group|n, not the stored group-A/group-B bracket names', function (): void {
    $this->withBrand();

    [$competition] = competitionFieldWithRosters(8, ['status' => CompetitionStatus::Running]);
    $stage = Stage::factory()->format('group_stage')->create(['competition_id' => $competition->id]);
    app(GenerateBracket::class)->handle($stage);
    app(EnsureStagePlan::class)->handle($stage);

    $result = app(CompetitionTimeline::class)->for($competition, CarbonImmutable::now());

    expect(array_map(fn ($round): string => $round->estimate->shape->key, $result->stages[0]->rounds))
        ->toBe(['group|1', 'group|2', 'group|3']);
});

/*
 * Final review, M1: a losers round-one match waiting for its second drop-in
 * — one side known, from the winners round-one match that already
 * finished, the other still to come from a winners round-one match still
 * being played — is not the same thing as a genuine bye, and must not be
 * counted as one.
 */
it('does not treat a losers round-one match with one known side as a bye (M1)', function (): void {
    $this->withBrand();

    [$competition] = competitionFieldWithRosters(8, ['status' => CompetitionStatus::Running]);
    $stage = Stage::factory()->format('double_elimination')->create(['competition_id' => $competition->id]);
    app(GenerateBracket::class)->handle($stage);

    // Play exactly one winners round-one match: its loser drops into a
    // losers round-one match whose other slot is still waiting on a
    // different, still-unplayed winners round-one match.
    $winnersFirst = CompetitionMatch::query()
        ->where('stage_id', $stage->id)->where('bracket', 'winners')->where('round', 1)
        ->orderBy('position')->first();

    [$a, $b] = array_values(competitionSidesOf($winnersFirst));
    app(RecordMatchResult::class)->handle($winnersFirst, [$a => 2, $b => 0], $a);
    app(AdvanceBracket::class)->handle($winnersFirst->fresh());

    $partial = CompetitionMatch::query()
        ->where('stage_id', $stage->id)->where('bracket', 'losers')->where('round', 1)
        ->get()
        ->first(fn (CompetitionMatch $match): bool => count(competitionSidesOf($match)) === 1);

    expect($partial)->not->toBeNull();

    $inputs = app(StageInputsLoader::class)->forCompetitions([$competition])[(string) $competition->getKey()][0];
    $fact = collect($inputs->facts)->firstWhere('matchId', $partial->id);

    expect($fact)->not->toBeNull()
        ->and($fact->isBye)->toBeFalse();
});
