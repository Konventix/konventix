<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\UpdateStagePlan;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\CompetitionTimeline;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;

/*
 * Board design §8.3. An undrawn single-elimination stage of eight (no
 * entrants yet, no max → the ladder's eight) from 18:00 at the defaults:
 * 65 + 80 + 95 minutes → 22:00.
 */
function endTestCompetition(CompetitionStatus $status = CompetitionStatus::Published): array
{
    $competition = Competition::factory()->create([
        'status' => $status,
        'starts_at' => '2026-11-20 18:00:00',
        'max_entrants' => null,
        'discipline_id' => Discipline::factory()->create(['avg_match_minutes' => 30])->id,
    ]);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    app(EnsureStagePlan::class)->handle($stage);

    return [$competition, $stage];
}

function endTestPlan(int $turnaround, int $reserve): StagePlanData
{
    return StagePlanData::validateAndCreate([
        'turnaroundMinutes' => $turnaround, 'reserveMinutes' => $reserve, 'calibrate' => true, 'roundOverrides' => [],
    ]);
}

// The fixtures start on the SX31 event day; the projection reads the clock, so it is frozen before the start.
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
});

it('projects an undrawn competition from its start through its stages', function (): void {
    $this->withBrand();
    [$competition] = endTestCompetition();

    $result = app(CompetitionTimeline::class)->for($competition);

    expect($result->projectedEndsAt?->toIso8601String())->toBe('2026-11-20T22:00:00+00:00')
        ->and($result->plannedEndsAt?->toIso8601String())->toBe('2026-11-20T22:00:00+00:00')
        ->and(count($result->stages))->toBe(1);
});

it('announces the projected end on a plan write, and not again for the same end', function (): void {
    $this->withBrand();
    Event::fake([CompetitionEndProjected::class]);
    [$competition, $stage] = endTestCompetition();

    // 60 + 10 for every round of three: 18:00 + 210 minutes = 21:30.
    app(UpdateStagePlan::class)->handle($stage, endTestPlan(60, 10));
    app(UpdateStagePlan::class)->handle($stage, endTestPlan(60, 10));

    Event::assertDispatchedTimes(CompetitionEndProjected::class, 1);
    Event::assertDispatched(CompetitionEndProjected::class, fn (CompetitionEndProjected $event): bool => $event->projectedEndsAt === '2026-11-20T21:30:00+00:00'
        && $event->competitionId === $competition->id
        && $event->eventId === $competition->event_id);

    expect(Competition::withoutBrandScope()->find($competition->id)->projected_ends_at_announced?->toIso8601String())
        ->toBe('2026-11-20T21:30:00+00:00');
});

it('tells nobody about a draft', function (): void {
    $this->withBrand();
    Event::fake([CompetitionEndProjected::class]);
    [, $stage] = endTestCompetition(CompetitionStatus::Draft);

    app(UpdateStagePlan::class)->handle($stage, endTestPlan(60, 10));

    Event::assertNotDispatched(CompetitionEndProjected::class);
});

it('announces on drift over fifteen minutes since the last emission, not under it', function (): void {
    $this->withBrand();
    Event::fake([CompetitionEndProjected::class]);
    [$competition] = endTestCompetition();

    $competition->forceFill(['projected_ends_at_announced' => '2026-11-20 21:50:00'])->save();
    expect(app(AnnounceProjectedEnd::class)->handle($competition->refresh(), onlyOnDrift: true))->toBeFalse();

    $competition->forceFill(['projected_ends_at_announced' => '2026-11-20 21:40:00'])->save();
    expect(app(AnnounceProjectedEnd::class)->handle($competition->refresh(), onlyOnDrift: true))->toBeTrue();

    Event::assertDispatchedTimes(CompetitionEndProjected::class, 1);
});

it('announces every competition of the event on a pause write', function (): void {
    $brand = $this->withBrand();
    Event::fake([CompetitionEndProjected::class]);
    [$competition] = endTestCompetition();

    // A quiz 19:00–20:00 pushes 22:00 to 23:00.
    app(CreatePause::class)->handle($brand->getKey(), $competition->event_id, PauseData::validateAndCreate([
        'label' => 'Quiz', 'startsAt' => '2026-11-20T19:00:00+00:00', 'endsAt' => '2026-11-20T20:00:00+00:00', 'kind' => 'stop',
    ]));

    Event::assertDispatched(CompetitionEndProjected::class, fn (CompetitionEndProjected $event): bool => $event->projectedEndsAt === '2026-11-20T23:00:00+00:00');
});

/*
 * Ruling P4: a previous stage without an `advance_count` hands the whole
 * field on. The estimate for the later stage must use the previous stage's
 * own resolved entrant count (12, from `max_entrants`) rather than
 * `EntrantCountLadder::FALLBACK` (8).
 */
it('estimates a later stage without an advance count from the previous stage\'s entrant count, not eight', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create([
        'status' => CompetitionStatus::Published,
        'starts_at' => '2026-11-20 18:00:00',
        'max_entrants' => 12,
        'discipline_id' => Discipline::factory()->create(['avg_match_minutes' => 30])->id,
    ]);
    $first = Stage::factory()->create(['competition_id' => $competition->id, 'sequence' => 1]);
    app(EnsureStagePlan::class)->handle($first);
    $second = Stage::factory()->create([
        'competition_id' => $competition->id,
        'sequence' => 2,
        'entry_source' => StageEntrySource::PreviousStage,
        'advance_count' => null,
    ]);
    app(EnsureStagePlan::class)->handle($second);

    $result = app(CompetitionTimeline::class)->for($competition);

    expect($result->stages)->toHaveCount(2)
        ->and($result->stages[0]->estimate->entrantCount)->toBe(12)
        ->and($result->stages[1]->estimate->entrantCount)->toBe(12);
});

/*
 * Final review, M2: two writers that both loaded the competition before
 * either wrote must not both announce. `$stale` stands in for the second
 * writer's copy, fetched before the first call's write lands.
 */
it('re-reads the competition under a lock before writing, so a second stale caller does not announce again', function (): void {
    $this->withBrand();
    Event::fake([CompetitionEndProjected::class]);
    [$competition] = endTestCompetition();

    $stale = Competition::withoutBrandScope()->find($competition->id);

    expect(app(AnnounceProjectedEnd::class)->handle($competition))->toBeTrue();
    expect(app(AnnounceProjectedEnd::class)->handle($stale))->toBeFalse();

    Event::assertDispatchedTimes(CompetitionEndProjected::class, 1);
});

/*
 * Final review, I3: a competition with no `starts_at` and no event start
 * anchors its timeline to `now`, which moves every time it is computed — the
 * board is right to render that, but announcing it would tell Agenda an end
 * that is never the same twice.
 */
it('announces nothing for a competition with no start and no event start', function (): void {
    $this->withBrand();
    Event::fake([CompetitionEndProjected::class]);

    $competition = Competition::factory()->create([
        'status' => CompetitionStatus::Published,
        'starts_at' => null,
        'max_entrants' => null,
        'discipline_id' => Discipline::factory()->create(['avg_match_minutes' => 30])->id,
    ]);
    $stage = Stage::factory()->create(['competition_id' => $competition->id]);
    app(EnsureStagePlan::class)->handle($stage);

    $result = app(CompetitionTimeline::class)->for($competition);
    expect($result->anchoredAtNow)->toBeTrue();

    expect(app(AnnounceProjectedEnd::class)->handle($competition->refresh()))->toBeFalse();

    Event::assertNotDispatched(CompetitionEndProjected::class);
});
