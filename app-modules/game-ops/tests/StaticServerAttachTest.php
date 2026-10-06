<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Data\ManualServerInput;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\StaticServerOptionsQuery;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * The desk attaches a catalogue server by id (spec B12): host, port, TV port
 * and both secrets are copied server-side onto a manual deployment that
 * records `static_server_id`, and a server another match still holds is
 * refused with that match named. The configure jobs are faked: these tests
 * stop at "ConfigureMatch was queued".
 */
beforeEach(function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class]);
    $this->brand = $this->withBrand();
    $this->game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    $this->server = StaticServer::factory()->create(['name' => 'Hall A', 'game_id' => $this->game->getKey(), 'tv_port' => 27020]);
    $this->serverId = (string) $this->server->getKey();
});

it('attaches a catalogue server by id and copies its address and secrets server-side', function (): void {
    $session = gameOpsNamedSession($this->game);

    $deployment = gameOpsDispatch(AttachManualServer::class, $session, null, $this->serverId);

    expect($deployment->provider)->toBe(DeploymentProvider::Manual)
        ->and($deployment->state)->toBe(DeploymentState::Ready)
        ->and($deployment->static_server_id)->toBe($this->serverId)
        ->and($deployment->host)->toBe('10.99.1.5')
        ->and($deployment->port)->toBe(27015)
        ->and($deployment->tv_port)->toBe(27020)
        ->and($deployment->manual_secrets)->toBe(['rcon_password' => 'static-rcon-secret', 'server_password' => 'static-join-secret'])
        ->and($session->refresh()->state)->toBe(MatchSessionState::Configuring);

    // A job payload never carries a password.
    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => ! str_contains(serialize($job), 'static-rcon-secret') && ! str_contains(serialize($job), 'static-join-secret'));
});

it('wipes the deployment\'s copy of the secrets on release and leaves the catalogue entry alone', function (): void {
    $deployment = gameOpsDispatch(AttachManualServer::class, gameOpsNamedSession($this->game), null, $this->serverId);

    gameOpsDispatch(ReleaseDeployment::class, $deployment);

    expect($deployment->refresh()->state)->toBe(DeploymentState::Released)
        ->and(DB::table('game_ops_deployments')->where('id', $deployment->getKey())->value('manual_secrets'))->toBeNull()
        ->and($this->server->refresh()->secret('rcon_password'))->toBe('static-rcon-secret');
});

it('leaves the join password out when the catalogue entry has none', function (): void {
    $server = StaticServer::factory()->create(['name' => 'Hall B', 'secrets' => ['rcon_password' => 'only-rcon']]);

    $deployment = gameOpsDispatch(AttachManualServer::class, gameOpsNamedSession($this->game), null, (string) $server->getKey());

    expect($deployment->manual_secrets)->toBe(['rcon_password' => 'only-rcon', 'server_password' => null]);
});

it('refuses a server another match holds, naming that match, before it releases anything', function (DeploymentState $state): void {
    $holder = gameOpsNamedSession($this->game, 'Rocket', 'Aqua');
    $holding = gameOpsBookStaticServer($this->server, $holder, $state);
    $asking = gameOpsNamedSession($this->game, 'Team Alpha', 'Team Beta');
    $lease = Deployment::factory()->ready()->create(['match_session_id' => $asking->getKey()]);

    expect(fn () => gameOpsDispatch(AttachManualServer::class, $asking, null, $this->serverId))
        ->toThrow(ValidationException::class, 'This server is in use by Rocket vs Aqua.');

    // The refusal rolled back with the whole attach: the asking session keeps
    // its lease and gets no second deployment, the holder keeps the server.
    expect($lease->refresh()->state)->toBe(DeploymentState::Ready)
        ->and(Deployment::withoutBrandScope()->where('match_session_id', $asking->getKey())->count())->toBe(1)
        ->and($holding->refresh()->state)->toBe($state);
    Queue::assertNotPushed(ConfigureMatch::class);
})->with([
    'ready' => [DeploymentState::Ready],
    'in use' => [DeploymentState::InUse],
]);

it('offers the server again once the holding deployment ended', function (DeploymentState $state): void {
    $holding = gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'));
    $holding->forceFill(['state' => $state])->save();

    $deployment = gameOpsDispatch(AttachManualServer::class, gameOpsNamedSession($this->game), null, $this->serverId);

    expect($deployment->static_server_id)->toBe($this->serverId);
})->with([
    'released' => [DeploymentState::Released],
    'failed' => [DeploymentState::Failed],
    'expired' => [DeploymentState::Expired],
]);

it('lets a session re-attach the server it already holds', function (): void {
    $session = gameOpsNamedSession($this->game);

    $first = gameOpsDispatch(AttachManualServer::class, $session, null, $this->serverId);
    $second = gameOpsDispatch(AttachManualServer::class, $session->refresh(), null, $this->serverId);

    expect($first->refresh()->state)->toBe(DeploymentState::Released)
        ->and($second->state)->toBe(DeploymentState::Ready)
        ->and(Deployment::withoutBrandScope()->where('static_server_id', $this->serverId)->whereNotIn('state', StaticServerUsage::freeStates())->count())->toBe(1);
});

it('refuses a catalogue server the match cannot use', function (string $kind, string $message): void {
    $session = gameOpsNamedSession($this->game);

    if ($kind === 'disabled') {
        $id = (string) StaticServer::factory()->disabled()->create(['name' => 'Off'])->getKey();
    } elseif ($kind === 'other game') {
        $id = (string) StaticServer::factory()->create(['name' => 'Other game', 'game_id' => Game::factory()->create()->getKey()])->getKey();
    } elseif ($kind === 'other brand') {
        $this->withBrand(Brand::factory()->create());
        $id = (string) StaticServer::factory()->create(['name' => 'Foreign'])->getKey();
        $this->withBrand($this->brand);
    } elseif ($kind === 'no rcon') {
        $id = (string) StaticServer::factory()->create(['name' => 'No rcon', 'secrets' => ['server_password' => 'join']])->getKey();
    } else {
        $id = (string) Str::ulid();
    }

    expect(fn () => gameOpsDispatch(AttachManualServer::class, $session, null, $id))
        ->toThrow(ValidationException::class, $message);

    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and(Deployment::withoutBrandScope()->where('match_session_id', $session->getKey())->count())->toBe(0);
    Queue::assertNotPushed(ConfigureMatch::class);
})->with([
    'disabled' => ['disabled', 'This server is not available for this match.'],
    'other game' => ['other game', 'This server is not available for this match.'],
    'other brand' => ['other brand', 'This server is not available for this match.'],
    'unknown id' => ['unknown', 'This server is not available for this match.'],
    'no rcon' => ['no rcon', 'This server has no RCON password stored. Add it under Game servers.'],
]);

it('takes exactly one of typed details and a catalogue id, and typed details leave no catalogue link', function (): void {
    $session = gameOpsNamedSession($this->game);

    expect(fn () => gameOpsDispatch(AttachManualServer::class, $session))->toThrow(InvalidArgumentException::class);
    expect(fn () => gameOpsDispatch(AttachManualServer::class, $session, new ManualServerInput('10.99.2.7', 27015, 'typed-rcon', null), $this->serverId))->toThrow(InvalidArgumentException::class);

    $typed = gameOpsDispatch(AttachManualServer::class, $session, new ManualServerInput('10.99.2.7', 27016, 'typed-rcon', 'typed-join'));

    expect($typed->static_server_id)->toBeNull()
        ->and($typed->host)->toBe('10.99.2.7')
        ->and($typed->manual_secrets)->toBe(['rcon_password' => 'typed-rcon', 'server_password' => 'typed-join']);
});

it('backs the double-booking rule with a unique index on non-terminal deployments', function (): void {
    gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'));

    expect(fn () => DB::transaction(fn () => gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game))))
        ->toThrow(QueryException::class);
});

it('lets the unique index admit a terminal deployment next to a non-terminal one of the same server', function (): void {
    gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'), DeploymentState::Released);
    gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game, 'Old', 'Older'), DeploymentState::Failed);
    $live = gameOpsBookStaticServer($this->server, gameOpsNamedSession($this->game));

    expect(Deployment::withoutBrandScope()->where('static_server_id', $this->serverId)->count())->toBe(3)
        ->and($live->state)->toBe(DeploymentState::Ready);
});

it('offers the enabled servers of the session\'s brand for its game, plus the any-game ones, with who holds them', function (): void {
    $other = Game::factory()->create();
    StaticServer::factory()->create(['name' => 'A any']);
    StaticServer::factory()->create(['name' => 'C other game', 'game_id' => $other->getKey()]);
    StaticServer::factory()->disabled()->create(['name' => 'D disabled']);
    $busy = StaticServer::factory()->create(['name' => 'E busy']);
    gameOpsBookStaticServer($busy, gameOpsNamedSession($this->game, 'Rocket', 'Aqua'));
    $this->withBrand(Brand::factory()->create());
    StaticServer::factory()->create(['name' => 'F foreign']);
    $this->withBrand($this->brand);

    $rows = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))
        ->query(StaticServerOptionsQuery::class, (string) $this->brand->getKey(), (string) $this->game->getKey())
        ->get();

    $attributes = $rows->map(fn (StaticServer $row): array => $row->getAttributes())->values()->all();

    // Derivation: "Hall A" (this game) and the any-game servers, enabled only,
    // this brand only, by name.
    expect($rows->pluck('name')->all())->toBe(['A any', 'E busy', 'Hall A'])
        ->and($attributes[0]['in_use_session_id'])->toBeNull()
        ->and(StaticServerUsage::label($attributes[1]['in_use_sides']))->toBe('Rocket vs Aqua')
        ->and($attributes[2]['in_use_session_id'])->toBeNull();
});

it('denies the picker read to a person without operate-sessions', function (): void {
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);
    $this->actingAs($viewer);

    expect(fn () => app(ActionDispatcher::class)->query(StaticServerOptionsQuery::class, (string) $this->brand->getKey(), (string) $this->game->getKey()))
        ->toThrow(AuthorizationDenied::class);
});
