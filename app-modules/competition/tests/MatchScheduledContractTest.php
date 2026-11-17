<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\ScheduleMatch;
use Konventix\Competition\Enums\DisciplineKind;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;
use Konventix\GameOps\Events\GameCatalogued;

/**
 * `MatchScheduled` as GameOps 0.20.0 consumes it (D-GOP-08, Competition
 * SPEC "Public contract"): the sporting rules travel with the match —
 * the discipline's mode and map pool, the stage's best-of — and so do the
 * team names TMT2 shows, because GameOps must never ask Competition for
 * them. Every emission stamps `announced_at`, which `MatchCancelled` keys
 * on (Task 9).
 */
function contractTestNames(array $entrantIds): array
{
    $names = [];

    foreach ($entrantIds as $entrantId) {
        $entrant = Entrant::query()->findOrFail($entrantId);
        $names[$entrantId] = CompetitionTeam::query()->findOrFail($entrant->competition_team_id)->name;
    }

    return $names;
}

it('carries the discipline\'s mode and map pool, the stage\'s best-of and the team names, and stamps announced_at', function (): void {
    $brand = $this->withBrand();
    $discipline = Discipline::factory()->videoGame(pickerTestAnnounce((string) $brand->getKey()))->create([
        'game_mode' => 'competitive',
        'map_pool' => ['de_mirage', 'de_inferno', 'de_nuke'],
    ]);
    [$competition] = competitionFieldWithRosters(2, ['discipline_id' => $discipline->getKey()]);
    $stage = Stage::factory()->format('single_elimination', ['best_of' => 3])->create(['competition_id' => $competition->getKey()]);
    app(GenerateBracket::class)->handle($stage);
    $match = competitionMatchAt($stage->refresh(), 1, 1);
    $sides = array_values(competitionSidesOf($match));

    Event::fake([MatchScheduled::class]);

    app(ScheduleMatch::class)->handle($match, CarbonImmutable::parse('2026-11-21 15:00:00', 'UTC'));

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->gameId === $discipline->game_id
        && $event->gameMode === 'competitive'
        && $event->bestOf === 3
        && $event->mapPool === ['de_mirage', 'de_inferno', 'de_nuke']
        && $event->entrantIds === $sides
        && $event->entrantNames === contractTestNames($sides));

    expect($match->refresh()->announced_at)->not->toBeNull();
});

it('sends best-of 1, no mode and no maps for a discipline without a game, even with a mode stored', function (): void {
    $this->withBrand();
    $discipline = Discipline::factory()->create(['game_mode' => 'competitive', 'map_pool' => ['de_mirage']]);
    [$competition] = competitionFieldWithRosters(2, ['discipline_id' => $discipline->getKey()]);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);

    Event::fake([MatchScheduled::class]);

    app(ScheduleMatch::class)->handle($match, now()->addHour());

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->gameId === null
        && $event->gameMode === null
        && $event->bestOf === 1
        && $event->mapPool === []
        && count($event->entrantNames) === 2);
});

it('sends no maps for a video game without a mode', function (): void {
    $this->withBrand();
    $discipline = Discipline::factory()->videoGame()->create(['game_mode' => null, 'map_pool' => ['de_mirage']]);
    [$competition] = competitionFieldWithRosters(2, ['discipline_id' => $discipline->getKey()]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    Event::fake([MatchScheduled::class]);

    app(ScheduleMatch::class)->handle($match, now()->addHour());

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->gameMode === null && $event->mapPool === []);
});

// D-GOP-30 (A2, #780): the published capability is the one automation gate,
// the discipline's kind is a label. A tabletop discipline on an automated
// CS2 mode is announced with its game; one on a game played by hand is not,
// and neither is a mode projected before capabilities existed.
it('announces a tabletop discipline with its game when the mode is automated', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());
    $discipline = Discipline::factory()->create([
        'kind' => DisciplineKind::Tabletop, 'game_id' => $gameId, 'game_mode' => 'competitive', 'map_pool' => ['de_mirage'],
    ]);
    [$competition] = competitionFieldWithRosters(2, ['discipline_id' => $discipline->getKey()]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    Event::fake([MatchScheduled::class]);

    app(ScheduleMatch::class)->handle($match, now()->addHour());

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->gameId === $gameId
        && $event->gameMode === 'competitive'
        && $event->mapPool === ['de_mirage']);
});

it('announces no game for a discipline whose game is played by hand, whatever its kind', function (DisciplineKind $kind): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey(), name: 'Minecraft Varo', engine: 'manual');
    $discipline = Discipline::factory()->create(['kind' => $kind, 'game_id' => $gameId, 'game_mode' => 'competitive']);
    [$competition] = competitionFieldWithRosters(2, ['discipline_id' => $discipline->getKey()]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    Event::fake([MatchScheduled::class]);

    app(ScheduleMatch::class)->handle($match, now()->addHour());

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->gameId === null
        && $event->gameMode === null
        && $event->mapPool === []);
})->with([DisciplineKind::Tabletop, DisciplineKind::VideoGame]);

it('announces no game for a mode projected without capabilities', function (): void {
    $brand = $this->withBrand();
    $gameId = (string) Str::ulid();
    event(new GameCatalogued(
        gameId: $gameId,
        brandId: (string) $brand->getKey(),
        name: 'Counter-Strike 2',
        slug: 'counter-strike-2',
        iconMediaId: null,
        engine: 'cs2',
        modes: [['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5]],
    ));
    $discipline = Discipline::factory()->videoGame($gameId)->create(['game_mode' => 'competitive', 'map_pool' => ['de_mirage']]);
    [$competition] = competitionFieldWithRosters(2, ['discipline_id' => $discipline->getKey()]);
    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);

    Event::fake([MatchScheduled::class]);

    app(ScheduleMatch::class)->handle($match, now()->addHour());

    Event::assertDispatched(MatchScheduled::class, fn (MatchScheduled $event): bool => $event->gameId === null);
});

it('leaves announced_at empty for a match timed while a side is still to come', function (): void {
    $this->withBrand();
    [$competition] = competitionFieldWithRosters(4);
    $stage = competitionGeneratedStage($competition);
    $final = competitionMatchAt($stage, 2, 1);

    app(ScheduleMatch::class)->handle($final, now()->addHours(3));

    expect($final->refresh()->announced_at)->toBeNull();
});
