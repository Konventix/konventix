<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->system = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'));
    $this->game = $this->system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput());
    $this->modes = GameMode::withoutBrandScope()->where('game_id', $this->game->getKey())->get()->keyBy('key');
});

/**
 * The form as it comes back with only the competitive mode left in it.
 */
function gameOpsOnlyCompetitive(GameMode $competitive): array
{
    return [[
        'id' => (string) $competitive->getKey(),
        'key' => $competitive->key,
        'name' => $competitive->name,
        'teamSize' => $competitive->team_size,
        'spawnpointTemplate' => $competitive->spawnpoint_template,
        'ttlSeconds' => $competitive->ttl_seconds,
        'leadMinutes' => $competitive->lead_minutes,
    ]];
}

it('refuses to drop a mode a match session uses', function (): void {
    MatchSession::factory()->create(['game_id' => $this->game->getKey(), 'game_mode_id' => $this->modes['wingman']->getKey()]);

    try {
        $this->system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput(modes: gameOpsOnlyCompetitive($this->modes['competitive'])), $this->game);
        $this->fail('SaveGame dropped a mode a session uses.');
    } catch (ValidationException $refused) {
        expect($refused->errors())->toHaveKey('modes');
    }

    expect(GameMode::withoutBrandScope()->where('game_id', $this->game->getKey())->pluck('key')->sort()->values()->all())
        ->toBe(['competitive', 'wingman']);
});

it('still drops a mode no session uses', function (): void {
    MatchSession::factory()->create(['game_id' => $this->game->getKey(), 'game_mode_id' => $this->modes['competitive']->getKey()]);

    $this->system->dispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput(modes: gameOpsOnlyCompetitive($this->modes['competitive'])), $this->game);

    expect(GameMode::withoutBrandScope()->where('game_id', $this->game->getKey())->pluck('key')->all())->toBe(['competitive']);
});

it('keeps the database from deleting a mode a session points at', function (): void {
    MatchSession::factory()->create(['game_id' => $this->game->getKey(), 'game_mode_id' => $this->modes['wingman']->getKey()]);

    expect(fn () => GameMode::withoutBrandScope()->whereKey($this->modes['wingman']->getKey())->delete())
        ->toThrow(QueryException::class);
});
