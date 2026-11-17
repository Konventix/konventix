<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;

/**
 * @extends Factory<GameMode>
 */
class GameModeFactory extends Factory
{
    protected $model = GameMode::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'game_id' => Game::factory(),
            'key' => 'competitive-'.Str::lower(Str::random(5)),
            'name' => 'Competitive 5v5',
            'team_size' => 5,
            'provisioning' => 'spawnpoint',
            'spawnpoint_template' => 'cs2-competitive',
            'ttl_seconds' => 7200,
            'lead_minutes' => 10,
            'sort_order' => 0,
        ];
    }
}
