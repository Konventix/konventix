<?php

declare(strict_types=1);

use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->mode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    gameOpsFakeHandler();
});

it('starts the server lead minutes before the match, and not earlier', function (): void {
    $due = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id, 'scheduled_at' => now()->addMinutes(9)]);
    $later = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id, 'scheduled_at' => now()->addMinutes(30)]);

    $this->artisan('game-ops:tick')->assertSuccessful();

    expect($due->refresh()->state)->toBe(MatchSessionState::Provisioning)
        ->and($later->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($this->provider->acquired)->toHaveCount(1);
});

it('uses each mode\'s own lead time', function (): void {
    $early = GameMode::factory()->create(['game_id' => $this->game->id, 'key' => 'long', 'lead_minutes' => 45]);
    $session = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $early->id, 'scheduled_at' => now()->addMinutes(30)]);

    $this->artisan('game-ops:tick')->assertSuccessful();

    expect($session->refresh()->state)->toBe(MatchSessionState::Provisioning);
});

it('leaves a brand alone that switched the module off', function (): void {
    $session = MatchSession::factory()->create(['game_id' => $this->game->id, 'game_mode_id' => $this->mode->id, 'scheduled_at' => now()->addMinute()]);
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->artisan('game-ops:tick')->assertSuccessful();

    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($this->provider->acquired)->toBe([]);
});
