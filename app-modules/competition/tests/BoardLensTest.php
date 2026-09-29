<?php

declare(strict_types=1);

use Konventix\Competition\Board\People\PersonLens;
use Konventix\Competition\Data\BoardPersonMatchData;
use Konventix\Competition\Enums\MatchState;

function lensMatch(string $id, string $stage, string $key, bool $playable, MatchState $state = MatchState::Scheduled, ?string $at = null): BoardPersonMatchData
{
    return new BoardPersonMatchData($id, 'c-'.$stage, 'Cup '.$stage, $stage, $key, null, (int) substr($key, 1), '—', $state, $at, $playable);
}

it('counts only playable matches as load, and distinct stages as blocks', function (): void {
    // Anna (team A) plays: a playable match in stage s1 against B, a later
    // round in s1 against C (not playable yet), a playable match in s2
    // against D. Ben (team B) has one playable match.
    $lens = PersonLens::of(
        [
            ['match' => lensMatch('m1', 's1', '|1', true, at: '2026-11-20T18:00:00+00:00'), 'sides' => ['eA', 'eB']],
            ['match' => lensMatch('m2', 's1', '|2', false), 'sides' => ['eA', 'eC']],
            ['match' => lensMatch('m3', 's2', '|1', true, MatchState::Live, '2026-11-20T17:30:00+00:00'), 'sides' => ['eA2', 'eD']],
        ],
        ['eA' => ['anna'], 'eA2' => ['anna'], 'eB' => ['ben'], 'eC' => ['cleo'], 'eD' => ['dan']],
        ['anna' => 'Anna', 'ben' => 'Ben', 'cleo' => 'Cleo', 'dan' => 'Dan'],
        ['eA' => 'A', 'eA2' => 'A2', 'eB' => 'B', 'eC' => 'C', 'eD' => 'D'],
    );

    $anna = $lens[0];

    expect($anna->name)->toBe('Anna')
        ->and($anna->load)->toBe(2)
        ->and($anna->blocks)->toBe(2)
        ->and($anna->liveMatch?->matchId)->toBe('m3')
        ->and($anna->nextUp?->matchId)->toBe('m3')
        ->and(count($anna->openMatches))->toBe(3)
        ->and(collect($anna->openMatches)->firstWhere('matchId', 'm1')?->opponentName)->toBe('B')
        // Sorted by load, then blocks: Anna (2, 2) before Ben/Dan (1, 1) before Cleo (0, 1).
        ->and(array_map(fn ($p): string => $p->name, $lens))->toBe(['Anna', 'Ben', 'Dan', 'Cleo']);
});

it('lists nobody without an open match', function (): void {
    expect(PersonLens::of([], ['eA' => ['anna']], ['anna' => 'Anna'], ['eA' => 'A']))->toBe([]);
});
