<?php

declare(strict_types=1);

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Support\StageMapPoolWarning;

/**
 * A2 (#780, CONTRACT-04): saving a stage whose best-of outgrows the
 * discipline's map pool warns, for a mode whose capabilities ask for a pool
 * of at least best-of maps. Never for a game played by hand.
 */
function stagePoolCompetition(string $gameId, array $mapPool, int $bestOf): Competition
{
    $discipline = Discipline::factory()->videoGame($gameId)->create(['game_mode' => 'competitive', 'map_pool' => $mapPool]);
    $competition = Competition::factory()->create(['discipline_id' => $discipline->getKey()]);
    Stage::factory()->format('single_elimination', ['best_of' => $bestOf])->create(['competition_id' => $competition->getKey()]);

    return $competition;
}

it('warns when a stage\'s best-of needs more maps than the pool holds', function (): void {
    $brand = $this->withBrand();
    $gameId = pickerTestAnnounce((string) $brand->getKey());

    expect(StageMapPoolWarning::forCompetition(stagePoolCompetition($gameId, ['de_mirage'], 3)))
        ->toContain('Best of 3')
        ->toContain('has 1');
});

it('stays quiet when the pool carries the best-of, and for a game played by hand', function (): void {
    $brand = $this->withBrand();
    $cs2 = pickerTestAnnounce((string) $brand->getKey());
    $manual = pickerTestAnnounce((string) $brand->getKey(), name: 'Table Tennis', engine: 'manual');

    expect(StageMapPoolWarning::forCompetition(stagePoolCompetition($cs2, ['de_mirage', 'de_nuke', 'de_inferno'], 3)))->toBeNull()
        ->and(StageMapPoolWarning::forCompetition(stagePoolCompetition($manual, [], 5)))->toBeNull();
});
