<?php

declare(strict_types=1);

use Konventix\GameOps\Matches\Tmt2\ElectionSteps;

/**
 * The veto GameOps derives from Competition's `best_of` (spec §6.4,
 * D-GOP-08). Team A is slot 1 and always acts first; bans and picks
 * alternate; the last map is played as a knife-for-sides decider.
 *
 * The table walks every pool size a CS2 tournament plausibly uses for
 * Bo1, Bo3 and Bo5 and simulates the election: whatever the sizes, exactly
 * `best_of` maps are played and exactly one map is left for the decider.
 */
function electionStepsBan(string $who): array
{
    return ['map' => ['mode' => 'BAN', 'who' => $who]];
}

function electionStepsPick(string $who, string $sidePicker): array
{
    return ['map' => ['mode' => 'PICK', 'who' => $who], 'side' => ['mode' => 'PICK', 'who' => $sidePicker]];
}

function electionStepsDecider(): array
{
    return ['map' => ['mode' => 'RANDOM_PICK'], 'side' => ['mode' => 'KNIFE']];
}

it('bans down to one map for a Bo1 on seven maps, team A first', function (): void {
    expect(ElectionSteps::for(1, 7))->toBe([
        electionStepsBan('TEAM_A'),
        electionStepsBan('TEAM_B'),
        electionStepsBan('TEAM_A'),
        electionStepsBan('TEAM_B'),
        electionStepsBan('TEAM_A'),
        electionStepsBan('TEAM_B'),
        electionStepsDecider(),
    ]);
});

it('bans, picks, bans and leaves the decider for a Bo3 on seven maps', function (): void {
    expect(ElectionSteps::for(3, 7))->toBe([
        electionStepsBan('TEAM_A'),
        electionStepsBan('TEAM_B'),
        electionStepsPick('TEAM_A', 'TEAM_B'),
        electionStepsPick('TEAM_B', 'TEAM_A'),
        electionStepsBan('TEAM_A'),
        electionStepsBan('TEAM_B'),
        electionStepsDecider(),
    ]);
});

it('bans twice then picks four for a Bo5 on seven maps', function (): void {
    expect(ElectionSteps::for(5, 7))->toBe([
        electionStepsBan('TEAM_A'),
        electionStepsBan('TEAM_B'),
        electionStepsPick('TEAM_A', 'TEAM_B'),
        electionStepsPick('TEAM_B', 'TEAM_A'),
        electionStepsPick('TEAM_A', 'TEAM_B'),
        electionStepsPick('TEAM_B', 'TEAM_A'),
        electionStepsDecider(),
    ]);
});

it('skips the opening bans when fewer than two maps can go', function (): void {
    // Bo3 on four maps: one ban in all, after the picks.
    expect(ElectionSteps::for(3, 4))->toBe([
        electionStepsPick('TEAM_A', 'TEAM_B'),
        electionStepsPick('TEAM_B', 'TEAM_A'),
        electionStepsBan('TEAM_A'),
        electionStepsDecider(),
    ])
        // A one-map pool is a fixed map with a knife round.
        ->and(ElectionSteps::for(1, 1))->toBe([electionStepsDecider()]);
});

it('plays exactly best_of maps and leaves one for the decider, for every pool size', function (int $bestOf, int $pool): void {
    $steps = ElectionSteps::for($bestOf, $pool);

    $remaining = $pool;
    $played = 0;
    $bans = 0;
    $picks = 0;

    foreach ($steps as $index => $step) {
        $isLast = $index === array_key_last($steps);

        if ($isLast) {
            expect($step)->toBe(electionStepsDecider())
                ->and($remaining)->toBe(1);
            $played++;

            continue;
        }

        expect($step['map']['mode'])->toBeIn(['BAN', 'PICK'])
            ->and($step['map']['who'])->toBeIn(['TEAM_A', 'TEAM_B']);

        if ($step['map']['mode'] === 'BAN') {
            expect($step)->not->toHaveKey('side');
            $bans++;
        } else {
            // The other team chooses the side on a picked map.
            expect($step['side']['who'])->not->toBe($step['map']['who']);
            $picks++;
            $played++;
        }

        $remaining--;
    }

    expect($played)->toBe($bestOf)
        ->and($bans)->toBe($pool - $bestOf)
        ->and($picks)->toBe($bestOf - 1)
        ->and($steps[0]['map']['who'] ?? 'TEAM_A')->toBe('TEAM_A');
})->with(function (): array {
    $cases = [];

    foreach ([1, 3, 5] as $bestOf) {
        for ($pool = $bestOf; $pool <= 9; $pool++) {
            $cases["Bo{$bestOf} on {$pool} maps"] = [$bestOf, $pool];
        }
    }

    return $cases;
});

it('refuses a pool smaller than the maps to play and a best_of below one', function (): void {
    expect(fn () => ElectionSteps::for(3, 2))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ElectionSteps::for(0, 7))->toThrow(InvalidArgumentException::class);
});
