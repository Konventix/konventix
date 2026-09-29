<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\EnsureStagePlan;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\Broadcasting\BoardChannel;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Board\Events\CompetitionBoardChanged;
use Konventix\Competition\Board\Events\MatchStarted;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Enums\CompetitionStatus;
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

dataset('board triggers', [
    'plan or pause write' => [fn (Competition $c): object => new BoardInputChanged($c->brand_id, $c->event_id)],
    'match started' => [fn (Competition $c): object => new MatchStarted((string) Str::ulid(), $c->id, $c->event_id, $c->brand_id, now()->toIso8601String())],
    'match scheduled' => [fn (Competition $c): object => new MatchScheduled((string) Str::ulid(), $c->id, $c->event_id, $c->brand_id, null, null, 1, now()->toIso8601String(), [])],
    'match finished' => [fn (Competition $c): object => new MatchFinished((string) Str::ulid(), $c->id, $c->brand_id, null, [], now()->toIso8601String())],
    'result corrected' => [fn (Competition $c): object => new MatchResultCorrected((string) Str::ulid(), $c->id, $c->brand_id, null, null, [], null, now()->toIso8601String())],
    'checked in' => [fn (Competition $c): object => new EntrantCheckedIn((string) Str::ulid(), $c->id, (string) Str::ulid(), $c->event_id, $c->brand_id, [], now()->toIso8601String(), false)],
]);

it('forgets the event\'s board and pings once on every trigger', function (Closure $trigger): void {
    $this->withBrand();
    Event::fake([CompetitionBoardChanged::class]);
    $competition = Competition::factory()->create();
    Cache::put(BoardCache::key($competition->event_id, 30), 'stale', 300);

    event($trigger($competition));

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse();
    Event::assertDispatchedTimes(CompetitionBoardChanged::class, 1);
    Event::assertDispatched(CompetitionBoardChanged::class, fn (CompetitionBoardChanged $e): bool => $e->eventId === $competition->event_id);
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
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    Event::fake([CompetitionEndProjected::class]);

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

    $data = CompetitionData::validateAndCreate(competitionAdminPayload($eventId, (string) $discipline->getKey(), [
        'maxEntrants' => null,
        'startsAt' => '2026-11-20T19:00:00+00:00',
    ]));

    app(UpdateCompetition::class)->handle($competition, $data);

    Event::assertDispatched(CompetitionEndProjected::class, fn (CompetitionEndProjected $e): bool => $e->competitionId === $competition->id
        && $e->projectedEndsAt === '2026-11-20T23:00:00+00:00');

    expect(Competition::withoutBrandScope()->find($competition->id)->projected_ends_at_announced?->toIso8601String())
        ->toBe('2026-11-20T23:00:00+00:00');
});
