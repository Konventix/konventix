<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\CloseLeaderboardStage;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\SeedStage;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\IllegalCompetitionStateTransitionException;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\Standing;
use Konventix\Competition\Seeding\PreviousStageField;
use Konventix\Competition\Seeding\StageCompletion;

/** Plays every open match of a stage, slot 1 winning 1:0, and computes its standings. */
function multiStagePlayOut(Stage $stage): void
{
    foreach (CompetitionMatch::withoutBrandScope()->where('stage_id', $stage->id)->orderBy('round')->orderBy('position')->get() as $match) {
        if ($match->state === MatchState::Finished) {
            continue;
        }

        $sides = competitionSidesOf($match);

        if (count($sides) < 2) {
            continue;
        }

        $settled = app(RecordMatchResult::class)->handle($match, [$sides[1] => 1, $sides[2] => 0], $sides[1]);
        // `RecordMatchResult` records; moving the winner on is `AdvanceBracket`'s
        // (the desk's settle path runs both, `SettlesAMatch`).
        app(AdvanceBracket::class)->handle($settled);
    }

    app(CalculateStandings::class)->handle($stage->refresh());
}

/** A group stage of eight (two groups of four) and single-elimination playoffs of four behind it. */
function multiStageCompetition(): array
{
    [$competition, $field] = competitionFieldWithRosters(8);
    $groups = competitionGeneratedStage($competition, 'group_stage');
    $groups->forceFill(['advance_count' => 4])->save();

    $playoffs = Stage::factory()
        ->entrySource(StageEntrySource::PreviousStage)
        ->create(['competition_id' => $competition->id, 'sequence' => 2, 'name' => 'Playoffs']);

    return [$competition, $groups, $playoffs, $field];
}

it('refuses to draw a later stage while the previous one is still being played', function (): void {
    $this->withBrand();
    [, , $playoffs] = multiStageCompetition();

    expect(fn () => app(GenerateBracket::class)->handle($playoffs))
        ->toThrow(StageDrawRefusedException::class, 'previous stage');
});

it('draws the second stage from the top advance_count of the first stage\'s standings', function (): void {
    $this->withBrand();
    [, $groups, $playoffs] = multiStageCompetition();
    multiStagePlayOut($groups);

    expect(app(StageCompletion::class)->isDone($groups->refresh()))->toBeTrue();

    app(GenerateBracket::class)->handle($playoffs);

    // Ruling T5: a group stage's round robin can genuinely tie three ways on
    // both points and difference (a rock-paper-scissors cycle among the
    // entrants who all lost to the group's winner), which a single
    // field-wide sort by (placement, group) would let one group's tied tail
    // crowd out the other group's turn. So `$expected` is derived the same
    // way `PreviousStageField` is documented to draw a group stage: rank
    // each group's own standings — placement, then points, then entrant_id —
    // into a 1..n position, then interleave every group at each position
    // (every group's 1st before any group's 2nd).
    $expected = Standing::withoutBrandScope()
        ->where('stage_id', $groups->id)
        ->get(['entrant_id', 'group', 'placement', 'points'])
        ->groupBy('group')
        ->flatMap(fn ($members, $group) => $members
            ->sort(fn (Standing $a, Standing $b): int => [$a->placement, -$a->points, (string) $a->entrant_id]
                <=> [$b->placement, -$b->points, (string) $b->entrant_id])
            ->values()
            ->map(fn (Standing $standing, int $index): array => [
                'position' => $index + 1,
                'group' => $group,
                'entrant_id' => (string) $standing->entrant_id,
            ]))
        ->sortBy([['position', 'asc'], ['group', 'asc']])
        ->pluck('entrant_id')
        ->take(4)
        ->values()
        ->all();

    $playoffs->refresh();

    expect($playoffs->drawn_entrant_ids)->toBe($expected)
        // Both groups' winners and runners-up: two of each group.
        ->and(Standing::withoutBrandScope()->whereIn('entrant_id', $expected)->where('stage_id', $groups->id)
            ->pluck('group')->countBy()->values()->all())->toBe([2, 2]);
});

it('breaks a group placement tie by points before falling back to entrant_id', function (): void {
    $this->withBrand();
    [$competition, $field] = competitionFieldWithRosters(4);

    $previous = Stage::factory()->format('group_stage')->create([
        'competition_id' => $competition->id,
        'sequence' => 1,
        'advance_count' => 2,
    ]);

    // A shape `CalculateStandings` itself never produces — its tie predicate
    // requires points *and* difference to match — forced here to pin that
    // `PreviousStageField` breaks a level `placement` by `points` before
    // ever reaching `entrant_id`. The higher entrant_id holds the higher
    // points: an entrant_id-first order would get this backwards.
    $lowId = $field[0]->id < $field[1]->id ? $field[0] : $field[1];
    $highId = $lowId->is($field[0]) ? $field[1] : $field[0];

    Standing::create([
        'competition_id' => $competition->id,
        'stage_id' => $previous->id,
        'entrant_id' => $lowId->id,
        'group' => 'group-A',
        'placement' => 1,
        'points' => 3,
        'computed_at' => now(),
    ]);
    Standing::create([
        'competition_id' => $competition->id,
        'stage_id' => $previous->id,
        'entrant_id' => $highId->id,
        'group' => 'group-A',
        'placement' => 1,
        'points' => 9,
        'computed_at' => now(),
    ]);

    $playoffs = Stage::factory()
        ->entrySource(StageEntrySource::PreviousStage)
        ->create(['competition_id' => $competition->id, 'sequence' => 2]);

    expect(app(PreviousStageField::class)->entrantIds($playoffs))
        ->toBe([(string) $highId->id, (string) $lowId->id]);
});

it('refuses to seed a stage that takes its field from the previous stage', function (): void {
    $this->withBrand();
    [, , $playoffs] = multiStageCompetition();

    expect(fn () => app(SeedStage::class)->handle($playoffs))
        ->toThrow(StageDrawRefusedException::class, 'standings');
});

it('is not done while a swiss stage still has rounds to pair', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    $swiss = competitionGeneratedStage($competition, 'swiss');
    multiStagePlayOut($swiss);

    // Round one of three is played; rounds two and three are not paired yet.
    expect(app(StageCompletion::class)->isDone($swiss->refresh()))->toBeFalse();
});

it('calls a leaderboard done only once it is closed', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $board = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id]);

    expect(app(StageCompletion::class)->isDone($board))->toBeFalse();

    $board->forceFill(['closed_at' => now()])->save();

    expect(app(StageCompletion::class)->isDone($board->refresh()))->toBeTrue();
});

/*
 * -----------------------------------------------------------------------
 * Task 6: multi-stage in the console — add and remove a stage
 * -----------------------------------------------------------------------
 */

function multiStageUrl(string $path): string
{
    return 'http://admin.tournaments.test/admin'.$path;
}

it('adds a playoff stage behind the first and writes advance_count onto the stage people leave', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    $first = competitionGeneratedStage($competition, 'group_stage');
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->post(multiStageUrl("/competitions/{$competition->id}/stages"), [
            'name' => 'Playoffs',
            'format' => 'single_elimination',
            'entrySource' => 'previous_stage',
            'advanceCount' => 4,
        ])
        ->assertSessionHasNoErrors();

    $second = Stage::withoutBrandScope()->where('competition_id', $competition->id)->where('sequence', 2)->firstOrFail();

    expect($second->entry_source)->toBe(StageEntrySource::PreviousStage)
        ->and($second->format)->toBe('single_elimination')
        ->and(Stage::withoutBrandScope()->find($first->id)->advance_count)->toBe(4);
});

it('adds a Bo3 playoff stage and stores its typed settings', function (): void {
    // Final review I7 (§9.3): the add-stage form gains typed per-format
    // settings, so a playoff behind a group stage can be drawn as best-of-3
    // instead of the generator's Bo1 default.
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    competitionGeneratedStage($competition, 'group_stage');
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->post(multiStageUrl("/competitions/{$competition->id}/stages"), [
            'name' => 'Playoffs',
            'format' => 'single_elimination',
            'entrySource' => 'previous_stage',
            'advanceCount' => 4,
            'settings' => ['best_of' => 3],
        ])
        ->assertSessionHasNoErrors();

    $second = Stage::withoutBrandScope()->where('competition_id', $competition->id)->where('sequence', 2)->firstOrFail();

    expect($second->settings)->toBe(['best_of' => 3]);
});

it('refuses a previous_stage entry without an advance count, and ManageCompetitions is required', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    competitionGeneratedStage($competition, 'group_stage');

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    // A valid stage, so the refusal is `AddStage`'s capability (ADR-0015
    // step 4 §8 #2: the body is validated before the Action is asked).
    $this->actingAs($viewer)->post(multiStageUrl("/competitions/{$competition->id}/stages"), [
        'name' => 'Playoffs', 'format' => 'single_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 4,
    ])->assertForbidden();

    [, $admin] = competitionOperator();
    $this->actingAs($admin)
        ->post(multiStageUrl("/competitions/{$competition->id}/stages"), [
            'name' => 'Playoffs', 'format' => 'single_elimination', 'entrySource' => 'previous_stage',
        ])
        ->assertSessionHasErrors('advanceCount');
});

it('removes an undrawn later stage and refuses the first or a drawn one', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    $first = competitionGeneratedStage($competition, 'group_stage');
    $second = Stage::factory()->entrySource(StageEntrySource::PreviousStage)
        ->create(['competition_id' => $competition->id, 'sequence' => 2]);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)->delete(multiStageUrl("/competition-stages/{$first->id}"))->assertSessionHasErrors('desk');
    $this->actingAs($admin)->delete(multiStageUrl("/competition-stages/{$second->id}"))->assertSessionHasNoErrors();

    expect(Stage::withoutBrandScope()->find($second->id))->toBeNull();
});

it('clears the advance count of the stage before when the stage reading it is removed', function (): void {
    // #679: `advance_count` is "how many the next stage takes from this one".
    // With the next stage gone nothing reads it, and a signup-source stage
    // added afterwards must not inherit it into the board's estimate.
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    $first = competitionGeneratedStage($competition, 'group_stage');
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->post(multiStageUrl("/competitions/{$competition->id}/stages"), [
            'name' => 'Playoffs', 'format' => 'single_elimination', 'entrySource' => 'previous_stage', 'advanceCount' => 4,
        ])
        ->assertSessionHasNoErrors();

    expect(Stage::withoutBrandScope()->find($first->id)->advance_count)->toBe(4);

    $second = Stage::withoutBrandScope()->where('competition_id', $competition->id)->where('sequence', 2)->firstOrFail();

    $this->actingAs($admin)->delete(multiStageUrl("/competition-stages/{$second->id}"))->assertSessionHasNoErrors();

    expect(Stage::withoutBrandScope()->find($first->id)->advance_count)->toBeNull();
});

it('leaves the advance count alone when the removed stage took its field from signup', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    $first = competitionGeneratedStage($competition, 'group_stage');
    $first->forceFill(['advance_count' => 4])->save();
    $second = Stage::factory()->create(['competition_id' => $competition->id, 'sequence' => 2, 'name' => 'Side bracket']);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)->delete(multiStageUrl("/competition-stages/{$second->id}"))->assertSessionHasNoErrors();

    expect(Stage::withoutBrandScope()->find($second->id))->toBeNull()
        ->and(Stage::withoutBrandScope()->find($first->id)->advance_count)->toBe(4);
});

it('refuses to remove a stage that is not the last one', function (): void {
    // Final review M3: removing a middle stage would re-parent the stage
    // behind it onto an advance_count written for the one being removed.
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    competitionGeneratedStage($competition, 'group_stage');
    $middle = Stage::factory()->entrySource(StageEntrySource::PreviousStage)
        ->create(['competition_id' => $competition->id, 'sequence' => 2]);
    Stage::factory()->entrySource(StageEntrySource::PreviousStage)
        ->create(['competition_id' => $competition->id, 'sequence' => 3]);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)->delete(multiStageUrl("/competition-stages/{$middle->id}"))->assertSessionHasErrors('desk');

    expect(Stage::withoutBrandScope()->find($middle->id))->not->toBeNull();
});

it('gates canManage on the competition edit page by ManageCompetitions, not a hard-coded true', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(8);
    competitionGeneratedStage($competition, 'group_stage');

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);

    $this->actingAs($viewer)
        ->get(multiStageUrl("/competitions/{$competition->id}/edit"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/competitions/Edit')
            ->has('stages', 1)
            ->where('canManage', false));

    // A request boundary: Inertia's SsrState answers once per request and a
    // test's requests share one container (.ai/rules/tests.md).
    $this->app->forgetScopedInstances();

    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->get(multiStageUrl("/competitions/{$competition->id}/edit"))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canManage', true));
});

/*
 * -----------------------------------------------------------------------
 * Task 7: close a leaderboard, finish waits for the last stage, the desk
 * switches stages
 * -----------------------------------------------------------------------
 */

it('closes a leaderboard: standings computed, closed_at stamped, twice is a no-op', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $board = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id]);

    $this->travelTo('2026-11-21 14:00:00');
    $closed = app(CloseLeaderboardStage::class)->handle($board);
    $this->travelTo('2026-11-21 15:00:00');
    $again = app(CloseLeaderboardStage::class)->handle($closed);

    expect($closed->closed_at?->toIso8601String())->toBe('2026-11-21T14:00:00+00:00')
        ->and($again->closed_at?->toIso8601String())->toBe('2026-11-21T14:00:00+00:00');
});

it('refuses to close a bracket stage', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);

    expect(fn () => app(CloseLeaderboardStage::class)->handle(competitionGeneratedStage($competition)))
        ->toThrow(ResultSubmissionException::class);
});

it('keeps a multi-stage competition from finishing before its last stage is done', function (): void {
    $this->withBrand();
    [$competition, $groups, $playoffs] = multiStageCompetition();
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    expect(fn () => app(FinishCompetition::class)->handle($competition->refresh()))
        ->toThrow(IllegalCompetitionStateTransitionException::class, 'last stage');

    multiStagePlayOut($groups);
    app(GenerateBracket::class)->handle($playoffs);
    multiStagePlayOut($playoffs->refresh());
    multiStagePlayOut($playoffs->refresh());

    expect(app(FinishCompetition::class)->handle($competition->refresh())->status)->toBe(CompetitionStatus::Finished);
});

it('shows the stage the desk asked for and lists every stage', function (): void {
    $this->withBrand();
    [$competition, , $playoffs] = multiStageCompetition();
    $admin = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.manage-schedule'])[1];

    $this->actingAs($admin)
        ->get(multiStageUrl("/competitions/{$competition->id}/desk?stage={$playoffs->id}"))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('desk.stage.id', $playoffs->id)
            ->where('desk.stage.entrySource', 'previous_stage')
            ->has('desk.stages', 2));
});
