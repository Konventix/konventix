<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Models\Game;

/**
 * @extends Factory<Game>
 */
class GameFactory extends Factory
{
    protected $model = Game::class;

    /**
     * `brand_id` is left out: `BelongsToBrand` stamps the brand in context.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $suffix = Str::lower(Str::random(5));

        return [
            'name' => 'Counter-Strike 2 '.$suffix,
            'slug' => 'cs2-'.$suffix,
            'icon_media_id' => null,
            'engine' => GameEngine::Cs2,
            'is_active' => true,
        ];
    }

    public function retired(): static
    {
        return $this->state(fn (array $attributes): array => ['is_active' => false]);
    }
}
