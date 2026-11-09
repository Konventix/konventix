<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;

/**
 * An enabled any-game server with both secrets set. `brand_id` is left out:
 * `BelongsToBrand` stamps the brand in context.
 *
 * @extends Factory<StaticServer>
 */
class StaticServerFactory extends Factory
{
    /** @var class-string<StaticServer> */
    protected $model = StaticServer::class;

    public const string FUN_SECRET = 'kvxcs2_factory-fun-secret-0123456789abcdef';

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Server '.Str::upper(Str::random(5)),
            'game_id' => null,
            'kind' => ServerKind::Cs2,
            'host' => '10.99.1.5',
            'port' => 27015,
            'tv_port' => 27020,
            'rcon_port' => null,
            'secrets' => ['rcon_password' => 'static-rcon-secret', 'server_password' => 'static-join-secret'],
            'is_enabled' => true,
            'is_visible' => false,
            'client_version_mode' => ClientVersionMode::Game,
            'client_version' => null,
            'notes' => null,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['is_enabled' => false]);
    }

    public function minecraft(): static
    {
        return $this->state(fn (): array => [
            'kind' => ServerKind::MinecraftJava,
            'port' => ServerKind::MINECRAFT_DEFAULT_PORT,
            'tv_port' => null,
            'rcon_port' => ServerKind::MINECRAFT_DEFAULT_RCON_PORT,
            'secrets' => ['rcon_password' => 'mc-rcon-secret'],
        ]);
    }

    /**
     * A CS2 server switched to "fun server" (D-GOP-27): the log secret is
     * `FUN_SECRET`, its hash is what the webhook compares.
     */
    public function fun(): static
    {
        return $this->state(fn (): array => [
            'is_fun_server' => true,
            'chat_log_secret' => self::FUN_SECRET,
            'chat_token_hash' => hash('sha256', self::FUN_SECRET),
            'chat_token_rotated_at' => now(),
        ]);
    }

    public function visible(): static
    {
        return $this->state(fn (): array => ['is_visible' => true]);
    }

    public function forGame(Game $game): static
    {
        return $this->state(fn (): array => ['game_id' => $game->getKey()]);
    }
}
