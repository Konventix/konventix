<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\GameOps\Models\PlayerGameAccount;

/**
 * @extends Factory<PlayerGameAccount>
 */
class PlayerGameAccountFactory extends Factory
{
    protected $model = PlayerGameAccount::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => (string) Str::ulid(),
            'provider' => 'steam',
            'provider_user_id' => '7656119'.fake()->unique()->numerify('##########'),
            'linked_at' => now(),
        ];
    }
}
