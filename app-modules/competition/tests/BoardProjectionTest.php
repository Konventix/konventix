<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Konventix\Competition\Actions\CreatePause;
use Konventix\Competition\Actions\RecordMatchResult;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Board\BoardProjection;
use Konventix\Competition\Data\BoardData;
use Konventix\Competition\Data\PauseData;
use Konventix\Competition\Enums\BlockStatus;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\MatchServer;
use Konventix\Competition\Models\Stage;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * @return list<class-string<Data>>
 */
function boardDataNestedClasses(string $class, array $seen = []): array
{
    if (in_array($class, $seen, true)) {
        return $seen;
    }

    $seen[] = $class;
    $reflection = new ReflectionClass($class);
    $constructor = $reflection->getConstructor();

    if ($constructor === null) {
        return $seen;
    }

    // `DataCollectionOf` targets `TARGET_PROPERTY` only, so `newInstance()`
    // on the ReflectionParameter's own attribute list throws "cannot target
    // parameter" — a promoted constructor parameter is also a real property
    // of the same name, and that reflection instantiates the attribute fine.
    foreach ($constructor->getParameters() as $parameter) {
        $property = $reflection->getProperty($parameter->getName());
        $type = $property->getType();

        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), Data::class)) {
            $seen = boardDataNestedClasses($type->getName(), $seen);
        }

        foreach ($property->getAttributes(DataCollectionOf::class) as $attribute) {
            $seen = boardDataNestedClasses($attribute->newInstance()->class, $seen);
        }
    }

    return $seen;
}

/** A group stage of eight whose group A is played out 1:0 and whose group B is untouched. */
function projectionHalfDoneGroups(string $eventId): array
{
    [$competition] = competitionFieldWithRosters(8, [
        'status' => CompetitionStatus::Running,
        'event_id' => $eventId,
        'starts_at' => '2026-11-20 18:00:00',
    ]);
    $stage = competitionGeneratedStage($competition, 'group_stage');

    foreach (CompetitionMatch::withoutBrandScope()->where('stage_id', $stage->id)->where('bracket', 'group-A')->get() as $match) {
        $sides = competitionSidesOf($match);
        app(RecordMatchResult::class)->handle($match, [$sides[1] => 1, $sides[2] => 0], $sides[1]);
    }

    return [$competition, $stage];
}

it('projects an event\'s competitions into typed rows and blocks', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [$competition, $stage] = projectionHalfDoneGroups($eventId);

    $board = app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, CarbonImmutable::parse('2026-11-20 20:00', 'UTC'));
    $block = $board->rows[0]->blocks[0];

    expect($board->timezone)->toBe('Europe/Berlin')
        // competitionPublicEvent(): 2026-11-20 10:00 → 2026-11-22 18:00 Berlin.
        ->and($board->startsAt)->toBe('2026-11-20T09:00:00+00:00')
        ->and($board->rows[0]->competitionId)->toBe($competition->id)
        ->and($block->stageId)->toBe($stage->id)
        ->and($block->workDone)->toBe(0.5)
        ->and($block->dispersion)->toBe(1.0)
        ->and($block->status)->not->toBe(BlockStatus::NotStarted)
        ->and($board->rows[0]->slackState)->not->toBeNull()
        ->and(count($block->rounds))->toBe(3);
});

it('carries each competition\'s signup window, start and deadline on its row (#789)', function (): void {
    $brand = $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, [
        'status' => CompetitionStatus::Published,
        'signup_opens_at' => '2026-11-18 10:00:00',
        'signup_closes_at' => '2026-11-20 08:00:00',
        'starts_at' => '2026-11-20 17:00:00',
        'must_finish_by' => null,
    ]);
    Stage::factory()->create(['competition_id' => $competition->id]);

    $row = app(BoardProjection::class)->for($brand->getKey(), $competition->event_id)->rows[0];

    expect(CarbonImmutable::parse($row->signupOpensAt)->toDateTimeString())->toBe('2026-11-18 10:00:00')
        ->and(CarbonImmutable::parse($row->signupClosesAt)->toDateTimeString())->toBe('2026-11-20 08:00:00')
        ->and($row->startsAt)->not->toBeNull()
        ->and($row->mustFinishBy)->toBeNull();
});

it('renders the rows of an event nobody has told it the times of, without slack', function (): void {
    $brand = $this->withBrand();
    [$competition] = competitionFieldWithRosters(4, ['starts_at' => null, 'status' => CompetitionStatus::Published]);
    Stage::factory()->create(['competition_id' => $competition->id]);

    $board = app(BoardProjection::class)->for($brand->getKey(), $competition->event_id);

    expect($board->rows)->toHaveCount(1)
        ->and($board->rows[0]->slackMinutes)->toBeNull()
        ->and($board->rows[0]->slackState)->toBeNull()
        ->and($board->timezone)->toBeNull();
});

it('caps the window at 14 days when the event runs absurdly long', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    projectionHalfDoneGroups($eventId);
    // A typo'd year (2926 for 2026) once asked the demand slicer for
    // ~16 million boxes and took the worker down with it.
    EventSummary::withoutBrandScope()->where('brand_id', $brand->getKey())->where('event_id', $eventId)
        ->update(['ends_at' => '2926-11-22 18:00:00']);

    $board = app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, CarbonImmutable::parse('2026-11-20 20:00', 'UTC'));

    expect($board->startsAt)->toBe('2026-11-20T09:00:00+00:00')
        ->and($board->endsAt)->toBe('2026-12-04T09:00:00+00:00')
        ->and($board->demand)->toHaveCount(14 * 48);
});

it('caches per event and box, and forgets every box at once', function (): void {
    $brand = $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $cache = app(BoardCache::class);

    $cache->remember($brand->getKey(), $competition->event_id, 30);
    $cache->remember($brand->getKey(), $competition->event_id, 60);

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeTrue()
        ->and($cache->peek($competition->event_id))->not->toBeNull();

    $cache->forget($competition->event_id);

    expect(Cache::has(BoardCache::key($competition->event_id, 30)))->toBeFalse()
        ->and(Cache::has(BoardCache::key($competition->event_id, 60)))->toBeFalse()
        ->and(BoardCache::box('15'))->toBe(15)
        ->and(BoardCache::box('17'))->toBe(30);
});

it('never reads a board cached before the key version moved on (#375)', function (): void {
    $brand = $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);

    // What the previous release left behind: the unversioned key.
    Cache::put("competition:board:{$competition->event_id}:30", 'pre-rollout board', 300);

    $board = app(BoardCache::class)->remember($brand->getKey(), $competition->event_id, 30);

    expect($board)->toBeInstanceOf(BoardData::class)
        ->and(BoardCache::key($competition->event_id, 30))->toContain(':'.BoardCache::KEY_VERSION.':')
        ->and(BoardCache::key($competition->event_id, 30))->not->toBe("competition:board:{$competition->event_id}:30");
});

/**
 * P5 regression (I2, final review dated 2026-09-29): the suite's array
 * store never serialises, so `config/cache.php`'s `serializable_classes`
 * allowlist could go stale silently, the same trap `ObservabilityDashboardTest`
 * names for Pulse — this switches the store to serialising and reads the
 * cached board back twice, the way production Redis always does.
 * `projectionHalfDoneGroups()` gives rows, blocks and rounds with a plan;
 * a hand-entered pause fills the one nested class that fixture leaves empty.
 */
it('round-trips a full board through a serializing cache store', function (): void {
    config()->set('cache.stores.array.serialize', true);
    Cache::forgetDriver('array');

    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    projectionHalfDoneGroups($eventId);
    app(CreatePause::class)->handle($brand->getKey(), $eventId, PauseData::validateAndCreate([
        'label' => 'Night',
        'startsAt' => '2026-11-21T02:00:00+01:00',
        'endsAt' => '2026-11-21T09:00:00+01:00',
        'kind' => 'slow',
        'slowFactor' => 0.3,
    ]));

    $cache = app(BoardCache::class);
    $first = $cache->remember($brand->getKey(), $eventId, 30);
    $second = $cache->remember($brand->getKey(), $eventId, 30);

    expect($first->rows[0]->blocks)->not->toBeEmpty()
        ->and($first->rows[0]->blocks[0]->rounds)->not->toBeEmpty()
        ->and($first->pauses)->not->toBeEmpty()
        ->and($second)->toBeInstanceOf(BoardData::class)
        ->and($second->toArray())->toBe($first->toArray());
});

/**
 * The allowlist itself (I2): every `Data` class reachable from `BoardData`'s
 * constructor tree, found by reflection rather than named by hand, so a
 * future nested class (slice 4's lens, demand and collision rows) fails
 * this test by name instead of 500ing in production on its second read.
 */
it('lists every Data class nested in BoardData on cache.serializable_classes', function (): void {
    $classes = boardDataNestedClasses(BoardData::class);

    expect($classes)->toContain(BoardData::class)
        ->and(count($classes))->toBeGreaterThan(1);

    foreach ($classes as $class) {
        expect(config('cache.serializable_classes'))->toContain($class);
    }
});

it('counts an open match whose game-server session failed as blocked on the board (#423)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->getKey());
    [, $stage] = projectionHalfDoneGroups($eventId);
    $now = CarbonImmutable::parse('2026-11-20 20:00', 'UTC');

    $before = app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, $now)->rows[0]->blocks[0]->blockingShare;

    // Group B is untouched: six open matches, every side known. One lost its server.
    $open = CompetitionMatch::withoutBrandScope()->where('stage_id', $stage->id)->where('bracket', 'group-B')->orderBy('round')->orderBy('position')->get();
    $server = new MatchServer;
    $server->forceFill(['brand_id' => $brand->getKey(), 'match_id' => $open->first()->id, 'session_state' => 'server_lost', 'state_at' => now()->subMinutes(5)])->save();

    $after = app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, $now)->rows[0]->blocks[0]->blockingShare;

    expect($before)->toBe(0.0)
        ->and($after)->toEqualWithDelta(1 / 6, 0.0001);

    // The match finishes through the real path: the listener clears the badge
    // (#423) and the match is no longer open.
    $sides = competitionSidesOf($open->first());
    app(RecordMatchResult::class)->handle($open->first(), [$sides[1] => 1, $sides[2] => 0], $sides[1]);

    expect($server->refresh()->session_state)->toBeNull()
        ->and(app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, $now)->rows[0]->blocks[0]->blockingShare)->toBe(0.0);
});

it('counts, per round, the matches a call to play can still reach (#375)', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [, $stage] = projectionHalfDoneGroups($eventId);
    $now = CarbonImmutable::parse('2026-11-20 20:00', 'UTC');

    // Group B's first round is under way: both its matches are live.
    CompetitionMatch::withoutBrandScope()->where('stage_id', $stage->id)->where('bracket', 'group-B')->where('round', 1)
        ->update(['state' => MatchState::Live->value]);

    $rounds = collect(app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, $now)->rows[0]->blocks[0]->rounds);
    $first = $rounds->firstWhere('round', 1);
    $second = $rounds->firstWhere('round', 2);

    expect($first->openMatches)->toBeGreaterThan(0)
        ->and($first->callableMatches)->toBe(0)
        ->and($second->callableMatches)->toBe($second->openMatches)
        ->and($second->callableMatches)->toBeGreaterThan(0);
});

it('does not count a round as callable while neither side of its match is known (#375)', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->getKey());
    [$competition] = competitionFieldWithRosters(4, [
        'status' => CompetitionStatus::Running,
        'event_id' => $eventId,
        'starts_at' => '2026-11-20 18:00:00',
    ]);
    competitionGeneratedStage($competition);

    $rounds = collect(app(BoardProjection::class)->for($brand->getKey(), $eventId, 30, CarbonImmutable::parse('2026-11-20 20:00', 'UTC'))->rows[0]->blocks[0]->rounds);
    $first = $rounds->firstWhere('round', 1);
    $final = $rounds->firstWhere('round', 2);

    // The final is open but waits for both semi-final winners: a call to it
    // would reach nobody, so the button must not be offered (CallToPlay
    // enforces the same rule server-side).
    expect($first->callableMatches)->toBe(2)
        ->and($final->openMatches)->toBe(1)
        ->and($final->callableMatches)->toBe(0);
});
