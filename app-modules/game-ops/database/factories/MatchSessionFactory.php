<?php

declare(strict_types=1);

namespace Konventix\GameOps\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;

/**
 * No `brand_id`: `BelongsToBrand` stamps it from the brand in context. A
 * waiting 5v5 best-of-one with a seven-map pool, scheduled in an hour.
 *
 * @extends Factory<MatchSession>
 */
class MatchSessionFactory extends Factory
{
    /** @var class-string<MatchSession> */
    protected $model = MatchSession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'competition_match_id' => (string) Str::ulid(),
            'competition_id' => (string) Str::ulid(),
            'event_id' => (string) Str::ulid(),
            'game_id' => Game::factory(),
            'game_mode_id' => fn (array $attributes): string => (string) GameMode::factory()->create(['game_id' => $attributes['game_id']])->getKey(),
            // The session keeps its game's engine, as UpsertMatchSession pins it (A3).
            'engine' => fn (array $attributes): GameEngine => Game::withoutBrandScope()->findOrFail((string) $attributes['game_id'])->engine,
            'state' => MatchSessionState::Waiting,
            'scheduled_at' => now()->addHour(),
            'best_of' => 1,
            'map_pool' => ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_train'],
            'sides' => [
                ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Alpha', 'member_user_ids' => [(string) Str::ulid(), (string) Str::ulid()]],
                ['entrant_id' => (string) Str::ulid(), 'name' => 'Team Beta', 'member_user_ids' => [(string) Str::ulid(), (string) Str::ulid()]],
            ],
        ];
    }

    public function provisioning(): static
    {
        return $this->state(fn (): array => ['state' => MatchSessionState::Provisioning]);
    }

    public function configuring(): static
    {
        return $this->state(fn (): array => ['state' => MatchSessionState::Configuring]);
    }

    public function live(): static
    {
        return $this->state(fn (): array => [
            'state' => MatchSessionState::Live,
            'handler_match_id' => 'tmt-'.Str::lower(Str::random(6)),
            'webhook_token_hash' => hash('sha256', 'token'),
            'live_at' => now()->subMinutes(5),
            'last_handler_seen_at' => now()->subMinute(),
        ]);
    }

    public function failed(FailureReason $reason): static
    {
        return $this->state(fn (): array => [
            'state' => MatchSessionState::Failed,
            'failure_reason' => $reason,
            'failed_at' => now(),
        ]);
    }
}
