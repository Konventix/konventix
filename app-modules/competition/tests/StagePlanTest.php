<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Konventix\Competition\Actions\UpdateStagePlan;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;

it('creates a plan row with the format\'s flat defaults whenever the console creates a stage', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->create();
    $eventId = competitionConsoleEvent($brand);
    [, $admin] = competitionOperator();

    $this->actingAs($admin)
        ->post('http://admin.tournaments.test/admin/competitions', [
            'brand_id' => $brand->getKey(),
            ...competitionAdminPayload($eventId, $discipline->id, ['stageFormat' => 'swiss']),
        ])
        ->assertSessionHasNoErrors();

    $stage = Stage::withoutBrandScope()->latest('created_at')->firstOrFail();
    $plan = StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->firstOrFail();

    expect([$plan->turnaround_minutes, $plan->reserve_minutes, $plan->calibrate, $plan->round_overrides])
        ->toBe([50, 10, true, []]);
});

it('backfills plan rows for stages that predate the table, once', function (): void {
    $this->withBrand();
    $stage = Stage::factory()->create();
    StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->delete();

    Artisan::call('competition:board-backfill-plans');
    Artisan::call('competition:board-backfill-plans');

    expect(StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->count())->toBe(1);
});

it('writes the plan, keeps only real round overrides and tells the board', function (): void {
    $this->withBrand();
    Event::fake([BoardInputChanged::class]);
    $stage = Stage::factory()->create();

    $plan = app(UpdateStagePlan::class)->handle($stage, StagePlanData::validateAndCreate([
        'turnaroundMinutes' => 60,
        'reserveMinutes' => 15,
        'calibrate' => false,
        'plannedStartsAt' => '2026-11-20T21:00:00+01:00',
        'entrantCountOverride' => 12,
        'leaderboardMinutes' => null,
        'notes' => 'Friday night',
        'roundOverrides' => [
            '|2' => ['turnaround' => 90, 'reserve' => null],
            '|3' => ['turnaround' => null, 'reserve' => null],
            'nonsense' => ['turnaround' => 10],
        ],
    ]));

    expect($plan->turnaround_minutes)->toBe(60)
        ->and($plan->planned_starts_at?->toIso8601String())->toBe('2026-11-20T20:00:00+00:00')
        ->and($plan->round_overrides)->toBe(['|2' => ['turnaround' => 90]]);

    Event::assertDispatchedTimes(BoardInputChanged::class, 1);
});

it('refuses a plan write once the competition is over', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create(['status' => CompetitionStatus::Finished]);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);

    expect(fn () => app(UpdateStagePlan::class)->handle($stage, StagePlanData::validateAndCreate([
        'turnaroundMinutes' => 60, 'reserveMinutes' => 15, 'calibrate' => true, 'roundOverrides' => [],
    ])))->toThrow(CompetitionLifecycleException::class);
});
