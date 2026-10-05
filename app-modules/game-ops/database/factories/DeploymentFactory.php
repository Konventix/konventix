<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\MatchSession;

/**
 * An allocating Spawnpoint deployment of a new session, by default.
 *
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    /** @var class-string<Deployment> */
    protected $model = Deployment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'match_session_id' => MatchSession::factory(),
            'provider' => DeploymentProvider::Spawnpoint,
            'attempt' => 1,
            'lease_id' => 'lease-'.Str::lower(Str::random(16)),
            'state' => DeploymentState::Allocating,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (): array => [
            'state' => DeploymentState::Ready,
            'host' => '10.99.142.111',
            'port' => 27015,
            'tv_port' => 27020,
            'allocated_at' => now()->subMinute(),
            'expires_at' => now()->addHours(2),
        ]);
    }

    public function inUse(): static
    {
        return $this->ready()->state(fn (): array => ['state' => DeploymentState::InUse]);
    }

    public function manual(): static
    {
        return $this->state(fn (): array => [
            'provider' => DeploymentProvider::Manual,
            'lease_id' => null,
            'state' => DeploymentState::Ready,
            'host' => '192.168.10.20',
            'port' => 27015,
            'tv_port' => null,
            'manual_secrets' => ['rcon_password' => 'manual-rcon-secret', 'server_password' => 'join'],
        ]);
    }
}
