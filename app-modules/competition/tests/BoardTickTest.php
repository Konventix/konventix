<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\BoardProjection;
use Konventix\Competition\Data\BoardData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;
use Konventix\Event\Events\EventStarted;
use Konventix\Platform\Models\Brand;

/*
 * I3 (final review, dated 2026-09-29): one event's projection throwing must
 * not stop the sweep for the others. A real `BoardProjection` is final, so
 * this wraps the resolved instance rather than mocking or subclassing it,
 * and delegates every event but the chosen failing one to it.
 */
function boardTickThrowingProjectionFor(string $failingEventId): void
{
    $real = app(BoardProjection::class);

    app()->bind(BoardProjection::class, fn (): object => new class($real, $failingEventId)
    {
        public function __construct(
            private readonly BoardProjection $real,
            private readonly string $failingEventId,
        ) {}

        public function for(string $brandId, string $eventId, int $boxMinutes = 30, ?CarbonImmutable $now = null): BoardData
        {
            if ($eventId === $this->failingEventId) {
                throw new RuntimeException("Board projection exploded for {$eventId}");
            }

            return $this->real->for($brandId, $eventId, $boxMinutes, $now);
        }
    });
}

/**
 * A published competition of a running event (board design §6). The brand
 * and its module activation happen in the test closure, not in here:
 * `$this->withBrand()`/`$this->activateModule()` are protected TestCase
 * methods, and a plain Pest helper function calling them on a passed-in
 * TestCase fails with "Call to protected method" from global scope
 * (.ai/rules/tests.md) — only the resulting brand comes in.
 */
function tickRunningEvent(Brand $brand): Competition
{
    $eventId = competitionPublicEvent($brand->getKey());
    event(new EventStarted(eventId: $eventId, brandId: $brand->getKey(), startedAt: '2026-11-20T09:00:00+00:00'));

    $competition = Competition::factory()->create([
        'event_id' => $eventId,
        'status' => CompetitionStatus::Published,
        'starts_at' => '2026-11-20 18:00:00',
        'max_entrants' => null,
        'discipline_id' => Discipline::factory()->create(['avg_match_minutes' => 30])->id,
    ]);
    app(EnsureStagePlan::class)->handle(Stage::factory()->create(['competition_id' => $competition->id]));

    return $competition;
}

it('warms the board of every running event and announces a projected end once', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Event::fake([CompetitionEndProjected::class]);
    $competition = tickRunningEvent($brand);

    Artisan::call('competition:board-tick');
    Artisan::call('competition:board-tick');

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeTrue();
    Event::assertDispatchedTimes(CompetitionEndProjected::class, 1);
});

it('skips a brand with competition off', function (): void {
    $brand = $this->withBrand();
    $competition = tickRunningEvent($brand);

    Artisan::call('competition:board-tick');

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();
});

/*
 * Ruling P2: the tick also writes a per-event gauge snapshot that Task 32's
 * `competition_slack_minutes`/`competition_stages_stalled` gauges will read
 * instead of the board cache the tick itself keeps forgetting-and-rebuilding
 * — a Running competition, because the snapshot's slack-minutes map only
 * ever holds Running rows (the same reading Task 32's draft gauge used).
 */
it('writes a per-event gauge snapshot with the running competitions\' slack', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    event(new EventStarted(eventId: $eventId, brandId: $brand->getKey(), startedAt: '2026-11-20T09:00:00+00:00'));
    $this->activateModule('competition', $brand);

    [$competition] = competitionFieldWithRosters(4, [
        'status' => CompetitionStatus::Running,
        'event_id' => $eventId,
        'starts_at' => '2026-11-20 18:00:00',
        'max_entrants' => null,
        'discipline_id' => Discipline::factory()->create(['avg_match_minutes' => 30])->id,
    ]);
    competitionGeneratedStage($competition);

    Artisan::call('competition:board-tick');

    $snapshot = app(BoardCache::class)->gaugeSnapshot($eventId);

    expect($snapshot)->not->toBeNull()
        ->and($snapshot['brand_id'])->toBe($brand->getKey())
        ->and($snapshot['slack_minutes'])->toHaveKey($competition->slug)
        ->and($snapshot['stalled_stages'])->toBeInt();
});

it('does not stop the sweep when one event\'s projection throws', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $failing = tickRunningEvent($brand);
    $healthy = tickRunningEvent($brand);
    boardTickThrowingProjectionFor($failing->event_id);

    $exitCode = Artisan::call('competition:board-tick');

    expect($exitCode)->toBe(Command::FAILURE)
        ->and(Cache::has(BoardCache::key($failing->event_id, 30)))->toBeFalse()
        ->and(Cache::has(BoardCache::key($healthy->event_id, 30)))->toBeTrue()
        ->and(app(BoardCache::class)->gaugeSnapshot($failing->event_id))->toBeNull()
        ->and(app(BoardCache::class)->gaugeSnapshot($healthy->event_id))->not->toBeNull();
});
