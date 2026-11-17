<?php

declare(strict_types=1);

use Konventix\Competition\Data\DisciplineApiData;
use Konventix\Competition\Models\Discipline;

/**
 * D-GOP-31 (A2, #780): the engine owns "needs Steam". A discipline whose
 * signup rule is weaker than the account its game mode places players by
 * stays saveable (walk-ins, "Set up anyway"); the token API says so in
 * `warnings`, as the console's editor does.
 */
it('warns on the API answer when the signup rule is weaker than the mode\'s account, and only then', function (): void {
    $brand = $this->withBrand();
    $cs2 = pickerTestAnnounce((string) $brand->getKey());
    $manual = pickerTestAnnounce((string) $brand->getKey(), name: 'Table Tennis', engine: 'manual');

    $weak = Discipline::factory()->videoGame($cs2)->create(['game_mode' => 'competitive'])->refresh();
    $steam = Discipline::factory()->videoGame($cs2)->requiresLinkedProvider()->create(['game_mode' => 'competitive'])->refresh();
    $byHand = Discipline::factory()->videoGame($manual)->create(['game_mode' => 'competitive'])->refresh();

    expect(DisciplineApiData::ofDiscipline($weak)->warnings)->toHaveCount(1)
        ->and(DisciplineApiData::ofDiscipline($weak)->warnings[0])->toContain('Steam')
        ->and(DisciplineApiData::ofDiscipline($steam)->warnings)->toBe([])
        ->and(DisciplineApiData::ofDiscipline($byHand)->warnings)->toBe([]);
});
