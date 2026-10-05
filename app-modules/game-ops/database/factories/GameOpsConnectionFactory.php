<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Models\GameOpsConnection;

/**
 * @extends Factory<GameOpsConnection>
 */
class GameOpsConnectionFactory extends Factory
{
    protected $model = GameOpsConnection::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => ConnectionKind::Spawnpoint,
            'base_url' => 'https://spawnpoint-api-dev.example.org',
            'secrets' => [
                'token_url' => 'https://idp.example.test/application/o/token/',
                'client_id' => 'test-client',
                'username' => 'spawnpoint-konventix',
                'password' => 'factory-app-password',
                'webhook_hmac' => 'factory-hmac-secret',
            ],
        ];
    }

    public function spawnpoint(): static
    {
        return $this->state(fn (array $attributes): array => ['kind' => ConnectionKind::Spawnpoint]);
    }

    public function tmt2(): static
    {
        return $this->state(fn (array $attributes): array => [
            'kind' => ConnectionKind::Tmt2,
            'base_url' => 'http://tmt2.cs2.svc.cluster.local:8080',
            'secrets' => [
                'token' => 'factory-tmt2-token',
                'webhook_base_url' => 'http://konventix-web.konventix.svc.cluster.local:8000',
            ],
        ]);
    }
}
