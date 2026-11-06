<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\AdvanceBracket;
use Konventix\Competition\Actions\CalculateStandings;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Actions\UpdateStage;
use Konventix\Competition\Board\Estimation\TurnaroundDefaults;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Competition\Seeding\PreviousStageField;
use Konventix\Competition\Seeding\StageCompletion;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * "Edit a later stage" (#681): `UpdateStage` and `PUT /admin/competition-stages/{stage}`
 * under `competition.manage-competitions`.
 *
 * A stage has *started* when `Stage::hasStarted()` says so: drawn, closed, or
 * holding a match, a score entry, a standing or a call to play. Every
 * refusal is asked beside a success of the same setup and compares a snapshot
 * of everything the Action could have written, so "refused" means "nothing
 * happened". Helper names prefixed: Pest helpers are process-global.
 */
function updateStageUrl(Stage|string $stage): string
{
    return 'http://admin.tournaments.test/admin/competition-stages/'.($stage instanceof Stage ? $stage->getKey() : $stage);
}

/** @return array<string, mixed> */
function updateStageBody(array $overrides = []): array
{
    return [
        'name' => 'Grand Final',
        'format' => 'double_elimination',
        'entrySource' => 'previous_stage',
        'advanceCount' => 6,
        'settings' => ['best_of' => 3],
        ...$overrides,
    ];
}

/**
 * Eight entrants, a group stage drawn behind which a playoff stage waits
 * (advance 4), and a console admin. The playoff stage is undrawn.
 *
 * @return array{0: Competition, 1: Stage, 2: Stage, 3: User}
 */
function updateStageWorld(array $competitionAttributes = []): array
{
    [$competition] = competitionFieldWithRosters(8, $competitionAttributes);
    $first = competitionGeneratedStage($competition, 'group_stage');
    $first->forceFill(['advance_count' => 4])->save();
    $second = Stage::factory()->entrySource(StageEntrySource::PreviousStage)
        ->create(['competition_id' => $competition->id, 'sequence' => 2, 'name' => 'Playoffs']);
    app(EnsureStagePlan::class)->handle($second);
    [, $admin] = competitionOperator();

    return [$competition, $first->refresh(), $second->refresh(), $admin];
}

/** Everything the Action could have written, to prove a refusal wrote nothing. */
function updateStageSnapshot(): array
{
    return [
        'stages' => DB::table('competition_stages')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'plans' => DB::table('competition_stage_plans')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'competitions' => DB::table('competitions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'audit' => DB::table('audit_log_entries')->where('action', 'like', 'competition.%')->count(),
    ];
}

it('edits name, format, entry source, how many advance and the settings of a later stage', function (): void {
    $this->withBrand();
    [, $first, $second, $admin] = updateStageWorld();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody())->assertSessionHasNoErrors();

    $second->refresh();

    expect($second->name)->toBe('Grand Final')
        ->and($second->format)->toBe('double_elimination')
        ->and($second->entry_source)->toBe(StageEntrySource::PreviousStage)
        ->and($second->settings)->toBe(['best_of' => 3])
        ->and($second->sequence)->toBe(2)
        // Asked on this stage, stored on the stage before (D-CMP-34).
        ->and($first->refresh()->advance_count)->toBe(6)
        ->and($second->advance_count)->toBeNull();
});

it('moves a stage to the signup field and clears the number it no longer reads', function (): void {
    $this->withBrand();
    [, $first, $second, $admin] = updateStageWorld();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['entrySource' => 'signup', 'advanceCount' => null]))
        ->assertSessionHasNoErrors();

    expect($second->refresh()->entry_source)->toBe(StageEntrySource::Signup)
        ->and($first->refresh()->advance_count)->toBeNull();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['advanceCount' => 5]))->assertSessionHasNoErrors();

    expect($second->refresh()->entry_source)->toBe(StageEntrySource::PreviousStage)
        ->and($first->refresh()->advance_count)->toBe(5);
});

it('lets a stage behind a finished stage be edited, and the new cut is who it draws', function (): void {
    // The cut is applied when the stage is drawn (`PreviousStageField`), not
    // when the stage before finishes: changing it for an undrawn stage cannot
    // corrupt a result, even behind a stage that is drawn and played.
    $this->withBrand();
    [, $first, $second, $admin] = updateStageWorld();

    foreach (CompetitionMatch::withoutBrandScope()->where('stage_id', $first->id)->orderBy('round')->orderBy('position')->get() as $match) {
        $sides = competitionSidesOf($match);

        if (count($sides) === 2) {
            $settled = app(RecordMatchResult::class)->handle($match, [$sides[1] => 1, $sides[2] => 0], $sides[1]);
            app(AdvanceBracket::class)->handle($settled);
        }
    }

    app(CalculateStandings::class)->handle($first->refresh());

    expect(app(StageCompletion::class)->isDone($first->refresh()))->toBeTrue()
        ->and(app(PreviousStageField::class)->entrantIds($second))->toHaveCount(4);

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['advanceCount' => 6]))->assertSessionHasNoErrors();

    expect(app(PreviousStageField::class)->entrantIds($second->refresh()))->toHaveCount(6);
});

it('recomputes what a Grand Prix hands on down the chain, and refuses to leave that ruleset while a stage reads it', function (): void {
    $this->withBrand();
    [$competition, , $second, $admin] = updateStageWorld();
    $second->forceFill(['format' => 'grand_prix', 'settings' => ['lobby_size' => 4, 'races' => 2, 'advance_per_lobby' => 1]])->save();
    $third = Stage::factory()->entrySource(StageEntrySource::PreviousStage)->create(['competition_id' => $competition->id, 'sequence' => 3, 'name' => 'Final']);
    $second->forceFill(['advance_count' => 2])->save();

    $before = updateStageSnapshot();

    // Leaving the Grand Prix would drop the number the final reads.
    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['format' => 'single_elimination', 'settings' => null]))
        ->assertSessionHasErrors('format');
    expect(updateStageSnapshot())->toBe($before);

    // Staying a Grand Prix with more per lobby: the final follows. The field
    // is the four that advance from the group stage: one lobby of four.
    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody([
        'format' => 'grand_prix',
        'advanceCount' => 4,
        'settings' => ['lobby_size' => 4, 'races' => 2, 'advance_per_lobby' => 3],
    ]))->assertSessionHasNoErrors();

    expect($second->refresh()->advance_count)->toBe(3)
        ->and($third->refresh()->advance_count)->toBeNull();
});

it('refuses with nothing written: a drawn stage, a stage with a match, a stage with a score entry and a closed one', function (): void {
    $this->withBrand();
    [$competition, , $second, $admin] = updateStageWorld();

    $drawn = Stage::factory()->entrySource(StageEntrySource::Signup)->create(['competition_id' => $competition->id, 'sequence' => 3, 'generated_at' => now()]);

    $matchOnly = Stage::factory()->entrySource(StageEntrySource::Signup)->create(['competition_id' => $competition->id, 'sequence' => 4]);
    CompetitionMatch::factory()->create(['competition_id' => $competition->id, 'stage_id' => $matchOnly->id]);

    $scored = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id, 'sequence' => 5]);
    $entrant = Entrant::withoutBrandScope()->where('competition_id', $competition->id)->firstOrFail();
    $entry = new ScoreEntry(['stage_id' => $scored->id, 'entrant_id' => $entrant->id, 'value' => 61.5, 'submitted_by_user_id' => (string) Str::ulid()]);
    $entry->save();

    $closed = Stage::factory()->leaderboard()->create(['competition_id' => $competition->id, 'sequence' => 6, 'closed_at' => now()]);

    // The control: the same body is accepted by the stage that has not started.
    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['name' => 'Fine']))->assertSessionHasNoErrors();
    expect($second->refresh()->name)->toBe('Fine');

    foreach ([$drawn, $matchOnly, $scored, $closed] as $stage) {
        expect($stage->hasStarted())->toBeTrue();

        $before = updateStageSnapshot();

        $this->actingAs($admin)->put(updateStageUrl($stage), updateStageBody())->assertSessionHasErrors('desk');

        expect(updateStageSnapshot())->toBe($before, $stage->name);
    }
});

it('refuses the first stage: it belongs to the competition form', function (): void {
    $this->withBrand();
    [, $first, , $admin] = updateStageWorld();
    $before = updateStageSnapshot();

    $this->actingAs($admin)->put(updateStageUrl($first), updateStageBody())->assertSessionHasErrors('desk');

    expect(updateStageSnapshot())->toBe($before);
});

it('refuses an undrawn first stage through this route as well', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(2);
    $only = Stage::factory()->create(['competition_id' => $competition->id]);
    [, $admin] = competitionOperator();
    $before = updateStageSnapshot();

    $this->actingAs($admin)->put(updateStageUrl($only), updateStageBody(['entrySource' => 'signup', 'advanceCount' => null]))->assertSessionHasErrors('desk');

    expect(updateStageSnapshot())->toBe($before);
});

it('refuses a competition that is over', function (): void {
    $this->withBrand();
    [$competition, , $second, $admin] = updateStageWorld();
    $competition->forceFill(['status' => CompetitionStatus::Cancelled])->save();
    $before = updateStageSnapshot();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody())->assertSessionHasErrors('desk');

    expect(updateStageSnapshot())->toBe($before);
});

it('refuses what adding refuses, with nothing written', function (array $body, string $field): void {
    $this->withBrand();
    [, , $second, $admin] = updateStageWorld();
    $before = updateStageSnapshot();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody($body))->assertSessionHasErrors($field);

    expect(updateStageSnapshot())->toBe($before);
})->with([
    'no name' => [['name' => ''], 'name'],
    'a name that is too long' => [['name' => str_repeat('x', 81)], 'name'],
    'an unknown format' => [['format' => 'hexathlon'], 'format'],
    'an unknown entry source' => [['entrySource' => 'lottery'], 'entrySource'],
    'previous stage without how many advance' => [['advanceCount' => null], 'advanceCount'],
    'how many advance below two' => [['advanceCount' => 1], 'advanceCount'],
    'a best-of out of range' => [['settings' => ['best_of' => 100]], 'settings.best_of'],
    'a Grand Prix ruleset a field cannot race under' => [['format' => 'grand_prix', 'settings' => ['lobby_size' => 1, 'races' => 0]], 'settings.lobby_size'],
]);

it('answers 403 without manage-competitions and writes nothing', function (): void {
    $this->withBrand();
    [, , $second] = updateStageWorld();
    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    $before = updateStageSnapshot();

    $this->actingAs($viewer)->put(updateStageUrl($second), updateStageBody())->assertForbidden();

    expect(updateStageSnapshot())->toBe($before);
});

it('answers 404 for another operator\'s stage and for a brand with Competition off', function (): void {
    $brand = $this->withBrand();
    [, , $second, $admin] = updateStageWorld();
    $everything = ['platform.access-admin', 'competition.view-competitions', 'competition.manage-competitions'];
    [, $stranger] = competitionOperator($everything, operator: Operator::factory()->create(), host: 'admin.elsewhere.test');

    // A second brand of the same operator, without the module.
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id]);
    $this->withBrand($other);
    $offCompetition = Competition::factory()->create();
    $offStage = Stage::factory()->create(['competition_id' => $offCompetition->id]);
    $offSecond = Stage::factory()->create(['competition_id' => $offCompetition->id, 'sequence' => 2]);
    $this->withBrand($brand);

    $before = updateStageSnapshot();

    $this->actingAs($stranger)->put('http://admin.elsewhere.test/admin/competition-stages/'.$second->id, updateStageBody())->assertNotFound();
    $this->actingAs($admin)->put(updateStageUrl($offSecond), updateStageBody())->assertNotFound();

    expect(updateStageSnapshot())->toBe($before)
        ->and($offStage->refresh()->name)->not->toBe('Grand Final');
});

it('gives the plan the new format\'s durations when nobody edited them, and keeps an edited plan', function (): void {
    $this->withBrand();
    [, , $second, $admin] = updateStageWorld();
    $plan = StagePlan::withoutBrandScope()->where('stage_id', $second->id)->firstOrFail();

    expect($plan->turnaround_minutes)->toBe(45)->and($plan->leaderboard_minutes)->toBeNull();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['format' => 'swiss', 'settings' => null]))->assertSessionHasNoErrors();

    expect($plan->refresh()->turnaround_minutes)->toBe(50);

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['format' => 'leaderboard', 'settings' => null]))->assertSessionHasNoErrors();

    expect($plan->refresh()->turnaround_minutes)->toBe(45)
        ->and($plan->leaderboard_minutes)->toBe(TurnaroundDefaults::LEADERBOARD_MINUTES);

    // An edited plan stays when the format changes, and keeps its start.
    $plan->forceFill(['turnaround_minutes' => 77, 'planned_starts_at' => '2026-11-20 20:00:00'])->save();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['format' => 'swiss', 'settings' => null]))->assertSessionHasNoErrors();

    expect($plan->refresh()->turnaround_minutes)->toBe(77)
        ->and($plan->planned_starts_at?->format('Y-m-d H:i'))->toBe('2026-11-20 20:00');

    // And a rename alone leaves the plan as it is.
    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody(['format' => 'swiss', 'name' => 'Swiss final', 'settings' => null]))->assertSessionHasNoErrors();

    expect($plan->refresh()->turnaround_minutes)->toBe(77);
});

it('re-announces the projected end of the programme when a stage changes', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    $discipline = Discipline::factory()->create(['avg_match_minutes' => 30]);
    $competition = Competition::factory()->forEvent($eventId)->status(CompetitionStatus::Published)->create([
        'discipline_id' => $discipline->getKey(),
        'max_entrants' => null,
        'starts_at' => '2026-11-20 18:00:00',
    ]);
    Stage::factory()->create(['competition_id' => $competition->getKey()]);
    $stage = app(AddStage::class)->handle($competition, StageData::from([
        'name' => 'Second bracket', 'format' => 'single_elimination', 'entrySource' => StageEntrySource::Signup, 'advanceCount' => null, 'settings' => null,
    ]));
    [, $admin] = competitionOperator();
    $announced = $competition->refresh()->projected_ends_at_announced?->toIso8601String();

    Event::fake([CompetitionEndProjected::class]);

    // Nine Swiss rounds instead of one elimination bracket: the end moves.
    $this->actingAs($admin)->put(updateStageUrl($stage), updateStageBody(['format' => 'swiss', 'entrySource' => 'signup', 'advanceCount' => null, 'settings' => ['total_rounds' => 9]]))
        ->assertSessionHasNoErrors();

    Event::assertDispatched(CompetitionEndProjected::class, fn (CompetitionEndProjected $e): bool => $e->competitionId === $competition->id
        && $e->projectedEndsAt !== $announced);

    expect($competition->refresh()->projected_ends_at_announced?->toIso8601String())->not->toBe($announced);
});

it('audits the edit as the organizer who made it, with the name and format only', function (): void {
    $this->withBrand();
    [, , $second, $admin] = updateStageWorld();

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody())->assertSessionHasNoErrors();

    $entry = DB::table('audit_log_entries')->where('action', 'competition.stage-updated')->sole();

    expect($entry->subject_id)->toBe($second->id)
        ->and($entry->actor_type)->toBe('user')
        ->and($entry->actor_user_id)->toBe($admin->id)
        ->and(json_decode((string) $entry->context, true))->toBe([
            'competition_id' => $second->competition_id,
            'name' => 'Grand Final',
            'format' => 'double_elimination',
        ]);
});

it('takes the competition row lock before it looks at the stage', function (): void {
    $this->withBrand();
    [, , $second, $admin] = updateStageWorld();
    $locks = [];

    DB::listen(function ($query) use (&$locks): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = preg_match('/from "(\w+)"/', $query->sql, $m) === 1 ? $m[1] : $query->sql;
        }
    });

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody())->assertSessionHasNoErrors();

    expect($locks)->toContain('competitions', 'competition_stages')
        ->and(array_search('competitions', $locks, true))->toBeLessThan(array_search('competition_stages', $locks, true));
});

it('loses to a draw that lands while the edit waits for the lock', function (): void {
    // The race itself: the stage is drawn in the instant between the
    // request's own look at it and the Action's lock. The Action reads the
    // stage again under the lock, so the draw wins and the edit is refused.
    $this->withBrand();
    [, , $second, $admin] = updateStageWorld();
    $before = updateStageSnapshot();
    $drawn = false;

    DB::beforeExecuting(function (string $query) use (&$drawn, $second): void {
        if ($drawn || ! str_contains(strtolower($query), 'for update') || ! str_contains($query, '"competitions"')) {
            return;
        }

        $drawn = true;
        DB::table('competition_stages')->where('id', $second->id)->update(['generated_at' => now()]);
    });

    $this->actingAs($admin)->put(updateStageUrl($second), updateStageBody())->assertSessionHasErrors('desk');

    expect($drawn)->toBeTrue()
        ->and($second->refresh()->name)->toBe('Playoffs')
        ->and(collect(updateStageSnapshot())->except('stages')->all())->toBe(collect($before)->except('stages')->all());
});
