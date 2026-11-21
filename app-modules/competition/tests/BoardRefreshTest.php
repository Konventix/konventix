<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\AddStage;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\Broadcasting\BoardChannel;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Board\Events\CompetitionBoardChanged;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Events\CompetitionDetailsChanged;
use Konventix\Competition\Events\CompetitionEndProjected;
use Konventix\Competition\Events\EntrantCheckedIn;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchResultCorrected;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * A published competition with a real `starts_at` and one undrawn stage
 * (board design §8.3): the timeline is anchored at that start, not at
 * `now()`, so `AnnounceProjectedEnd` would announce if it ran — exactly the
 * fixture the P3 boundary tests below need to prove a negative honestly.
 *
 * @return array{0: Competition, 1: Stage}
 */
function boardRefreshCompetitionWithRealStart(string $eventId): array
{
    $discipline = Discipline::factory()->create(['avg_match_minutes' => 30]);
    $competition = Competition::factory()
        ->forEvent($eventId)
        ->status(CompetitionStatus::Published)
        ->create([
            'discipline_id' => $discipline->getKey(),
            'max_entrants' => null,
            'starts_at' => '2026-11-20 18:00:00',
        ]);
    $stage = Stage::factory()->create(['competition_id' => $competition->getKey()]);
    app(EnsureStagePlan::class)->handle($stage);

    return [$competition, $stage];
}

dataset('board triggers', [
    'plan or pause write' => [fn (Competition $c): object => new BoardInputChanged($c->brand_id, $c->event_id)],
    'match started' => [fn (Competition $c): object => new MatchStarted((string) Str::ulid(), $c->id, $c->event_id, $c->brand_id, now()->toIso8601String())],
    'match scheduled' => [fn (Competition $c): object => new MatchScheduled((string) Str::ulid(), $c->id, $c->event_id, $c->brand_id, null, null, 1, now()->toIso8601String(), [])],
    'match finished' => [fn (Competition $c): object => new MatchFinished((string) Str::ulid(), $c->id, $c->brand_id, null, [], now()->toIso8601String())],
    'result corrected' => [fn (Competition $c): object => new MatchResultCorrected((string) Str::ulid(), $c->id, $c->brand_id, null, null, [], null, now()->toIso8601String())],
    'details changed' => [fn (Competition $c): object => new CompetitionDetailsChanged($c->id, $c->brand_id, $c->event_id, null, $c->name, $c->slug, 'published', null, now()->toIso8601String())],
    'checked in' => [fn (Competition $c): object => new EntrantCheckedIn((string) Str::ulid(), $c->id, (string) Str::ulid(), $c->event_id, $c->brand_id, [], now()->toIso8601String(), false)],
]);

/*
 * #374 (supersedes ruling P6): every trigger forgets the event's board at
 * once and pings it once, at the end of the request, through the
 * operator console's Reverb application.
 */
it('forgets the event\'s board on every trigger, and pings it once when the request ends', function (Closure $trigger): void {
    $this->withBrand();
    Event::fake([CompetitionBoardChanged::class]);
    $competition = Competition::factory()->create();
    Cache::put(BoardCache::key($competition->event_id, 30), 'stale', 300);

    event($trigger($competition));

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();
    Event::assertNotDispatched(CompetitionBoardChanged::class);

    app(DeferredCallbackCollection::class)->invoke();

    Event::assertDispatchedTimes(CompetitionBoardChanged::class, 1);
    Event::assertDispatched(CompetitionBoardChanged::class, fn (CompetitionBoardChanged $e): bool => $e->eventId === $competition->event_id);
})->with('board triggers');

/*
 * Ruling P2: `competition:board-tick` writes a per-event gauge snapshot
 * under `BoardCache::gaugeKey()` that Task 32's gauges will read; every
 * `RefreshBoard` trigger forgets the board (`BoardCache::key()`'s three
 * boxes) but must leave that snapshot alone, or a stalled alert would reset
 * on every match result instead of lagging the tick's five minutes.
 */
it('leaves the gauge snapshot in place when a board trigger forgets the board', function (Closure $trigger): void {
    $this->withBrand();
    Event::fake([CompetitionBoardChanged::class]);
    $competition = Competition::factory()->create();
    $snapshot = ['brand_id' => $competition->brand_id, 'slack_minutes' => ['open-cup' => 12], 'stalled_stages' => 1];
    Cache::put(BoardCache::gaugeKey($competition->event_id), $snapshot, BoardCache::GAUGE_TTL_SECONDS);
    Cache::put(BoardCache::key($competition->event_id, 30), 'stale', 300);

    event($trigger($competition));

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse()
        ->and(app(BoardCache::class)->gaugeSnapshot($competition->event_id))->toBe($snapshot);
})->with('board triggers');

it('broadcasts on the event\'s private board channel', function (): void {
    $changed = new CompetitionBoardChanged('01EVENT', 1_700_000_000_000);

    expect($changed->broadcastOn()->name)->toBe('private-competition-board.01EVENT')
        ->and($changed->broadcastAs())->toBe('competition.board.changed')
        ->and($changed->broadcastWith())->toBe(['version' => 1_700_000_000_000]);
});

it('lets a console user with ViewCompetitions of the operator\'s brand join, nobody else', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [$operator, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions']);
    [, $stranger] = competitionOperator(['platform.access-admin']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    app(ConsoleScope::class)->resolve($operator, $viewer);

    expect(app(BoardChannel::class)->join($viewer, $eventId))->toBeTrue()
        ->and(app(BoardChannel::class)->join($viewer, (string) Str::ulid()))->toBeFalse()
        ->and(app(BoardChannel::class)->join($stranger, $eventId))->toBeFalse();
});

/*
 * Ruling P3: a competition's start moving re-announces its projected end,
 * through `RefreshBoard` rather than `UpdateCompetition` calling
 * `AnnounceProjectedEnd` itself — `CompetitionRescheduled` names the
 * competition, so `RefreshBoard` resolves it brand-safely and re-announces.
 * An undrawn single-elimination stage of eight from 18:00 at the defaults:
 * 65 + 80 + 95 minutes -> 22:00 (board design §8.3, `CompetitionEndProjectedTest`).
 */
it('re-announces a competition\'s projected end when its start moves', function (): void {
    // Before the competition's start: the projection reads the clock, and the event day has passed (SX31).
    $this->travelTo(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    Event::fake([CompetitionEndProjected::class]);

    [$competition] = boardRefreshCompetitionWithRealStart($eventId);

    $data = CompetitionData::validateAndCreate(competitionAdminPayload($eventId, (string) $competition->discipline_id, [
        'maxEntrants' => null,
        'startsAt' => '2026-11-20T19:00:00+00:00',
    ]));

    app(UpdateCompetition::class)->handle($competition, $data);

    Event::assertDispatched(CompetitionEndProjected::class, fn (CompetitionEndProjected $e): bool => $e->competitionId === $competition->id
        && $e->projectedEndsAt === '2026-11-20T23:00:00+00:00');

    expect(Competition::withoutBrandScope()->find($competition->id)->projected_ends_at_announced?->toIso8601String())
        ->toBe('2026-11-20T23:00:00+00:00');
});

/*
 * Fix round 1 (task-18-review.md, both Important findings): the re-announce
 * is scoped to `CompetitionRescheduled` and the five stage actions only —
 * everything else that moves through `RefreshBoard` must forget and ping
 * without ever touching `AnnounceProjectedEnd`. The fixture below gives the
 * competition a real `starts_at` precisely so this is not a false negative:
 * if the old, unscoped code ran, it would find a real projected end to
 * announce.
 */
it('does not re-announce the projected end for a trigger P3 never named', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    Event::fake([CompetitionEndProjected::class]);

    [$competition] = boardRefreshCompetitionWithRealStart($eventId);

    event(new MatchFinished((string) Str::ulid(), $competition->id, $competition->brand_id, null, [], now()->toIso8601String()));

    Event::assertNotDispatched(CompetitionEndProjected::class);
});

it('re-announces the projected end when a stage is added', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    Event::fake([CompetitionEndProjected::class]);

    [$competition] = boardRefreshCompetitionWithRealStart($eventId);

    app(AddStage::class)->handle($competition, StageData::from([
        'name' => 'Second bracket',
        'format' => 'single_elimination',
        'entrySource' => StageEntrySource::Signup,
        'advanceCount' => null,
        'settings' => null,
    ]));

    Event::assertDispatched(CompetitionEndProjected::class, fn (CompetitionEndProjected $e): bool => $e->competitionId === $competition->id);
});

it('forgets and pings the old event\'s board as well when a competition moves to another event (#332)', function (): void {
    $this->withBrand();
    Event::fake([CompetitionBoardChanged::class]);
    $competition = Competition::factory()->create();
    $previous = (string) Str::ulid();
    Cache::put(BoardCache::key($previous, 30), 'stale', 300);
    Cache::put(BoardCache::key($competition->event_id, 30), 'stale', 300);

    event(new CompetitionDetailsChanged($competition->id, $competition->brand_id, $competition->event_id, $previous, $competition->name, $competition->slug, 'published', null, now()->toIso8601String()));

    expect(Cache::has(BoardCache::key($previous, 30)))->toBeFalse()
        ->and(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();

    app(DeferredCallbackCollection::class)->invoke();

    Event::assertDispatchedTimes(CompetitionBoardChanged::class, 2);
    Event::assertDispatched(CompetitionBoardChanged::class, fn (CompetitionBoardChanged $e): bool => $e->eventId === $previous);
    Event::assertDispatched(CompetitionBoardChanged::class, fn (CompetitionBoardChanged $e): bool => $e->eventId === $competition->event_id);
});

/*
 * R1 (competition sponsors and prizes): `CompetitionDetailsChanged` is also
 * emitted for drafts, for Sponsoring's read model. A draft is on no board, so
 * the board neither forgets nor pings for it; a published rename still does.
 */
it('neither forgets nor pings the board for a draft\'s rename, but does for a published one', function (): void {
    $this->withBrand();
    Event::fake([CompetitionBoardChanged::class]);
    $competition = Competition::factory()->create();
    Cache::put(BoardCache::key($competition->event_id, 30), 'stale', 300);

    event(new CompetitionDetailsChanged($competition->id, $competition->brand_id, $competition->event_id, null, $competition->name, $competition->slug, 'draft', null, now()->toIso8601String()));
    app(DeferredCallbackCollection::class)->invoke();

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeTrue();
    Event::assertNotDispatched(CompetitionBoardChanged::class);

    event(new CompetitionDetailsChanged($competition->id, $competition->brand_id, $competition->event_id, null, $competition->name, $competition->slug, 'published', null, now()->toIso8601String()));
    app(DeferredCallbackCollection::class)->invoke();

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();
    Event::assertDispatchedTimes(CompetitionBoardChanged::class, 1);
});
