<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\GameOps\Actions\AcquireServer;
use Konventix\GameOps\Actions\ApplyLeasePhase;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\RecordAllocationFailed;
use Konventix\GameOps\Actions\RecordLeaseMiss;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Actions\RetrySession;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Catalogue\CatalogueAnnouncement;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Enums\DeploymentProvider;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\FailureReason;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\MatchSessionState;
use Konventix\GameOps\Enums\Provisioning;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\HandleLeaseChanged;
use Konventix\GameOps\Jobs\ReleaseLease;
use Konventix\GameOps\Jobs\RequestLease;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\CatalogueServerProvider;
use Konventix\GameOps\Servers\ManualServerProvider;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ServerPoolBusy;
use Konventix\GameOps\Servers\ServerProviders;
use Konventix\GameOps\Servers\SpawnpointProvider;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * A5 (#783, D-GOP-29, D-GOP-32): provisioning is a setting of the game mode,
 * `none`, `spawnpoint` or `catalogue`, and the provider behind each is
 * `ServerProviders::for()`. The Spawnpoint path is covered by the suites that
 * existed before (lease, configure, go live, report, release); these tests
 * pin what is new: the setting and its backfill, the pool of the catalogue,
 * the places that used to branch on `DeploymentProvider::Manual`, and Retry
 * keeping a server that is not a lease. Helper names are prefixed
 * `provisioning`.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    ['game' => $this->game, 'mode' => $this->spawnpointMode] = gameOpsStage();
    $this->provider = gameOpsFakeProvider();
    $this->handler = gameOpsFakeHandler();
    $this->catalogueMode = provisioningMode($this->game, Provisioning::Catalogue, ['key' => 'lan']);
});

/**
 * A mode of `$game` with the lease settings only where the provisioning has them.
 *
 * @param  array<string, mixed>  $attributes
 */
function provisioningMode(Game $game, Provisioning $provisioning, array $attributes = []): GameMode
{
    return GameMode::factory()->create([
        'game_id' => $game->id,
        'key' => 'mode-'.Str::lower(Str::random(5)),
        'provisioning' => $provisioning,
        'spawnpoint_template' => $provisioning->needsLease() ? 'cs2-competitive' : null,
        'ttl_seconds' => $provisioning->needsLease() ? 7200 : null,
        'lead_minutes' => $provisioning->needsLease() ? 10 : null,
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function provisioningSession(Game $game, GameMode $mode, array $attributes = []): MatchSession
{
    return MatchSession::factory()->create([
        'game_id' => $game->id,
        'game_mode_id' => $mode->id,
        'scheduled_at' => now()->addMinutes(5),
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function provisioningServer(array $attributes = []): StaticServer
{
    return StaticServer::factory()->create($attributes);
}

function provisioningAssign(StaticServer $server, string $eventId): void
{
    DB::table('game_ops_static_server_events')->insert([
        'id' => (string) Str::ulid(),
        'brand_id' => $server->brand_id,
        'static_server_id' => $server->getKey(),
        'event_id' => $eventId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

// --- the setting -----------------------------------------------------------

it('stores provisioning per mode and keeps the lease settings only where a lease has them', function (): void {
    $input = gameOpsGameInput(modes: [
        ['key' => 'lease', 'name' => 'Lease', 'teamSize' => 5, 'provisioning' => 'spawnpoint', 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
        ['key' => 'pool', 'name' => 'Pool', 'teamSize' => 5, 'provisioning' => 'catalogue', 'spawnpointTemplate' => 'left-over', 'ttlSeconds' => 3600, 'leadMinutes' => 20],
        ['key' => 'hand', 'name' => 'Hand', 'teamSize' => 2, 'provisioning' => 'none', 'spawnpointTemplate' => 'left-over', 'ttlSeconds' => 3600, 'leadMinutes' => 20],
    ]);

    $game = gameOpsDispatch(SaveGame::class, (string) $this->brand->getKey(), $input);
    $modes = GameMode::withoutBrandScope()->where('game_id', $game->id)->get()->keyBy('key');

    expect($modes['lease']->provisioning)->toBe(Provisioning::Spawnpoint)
        ->and([$modes['lease']->spawnpoint_template, $modes['lease']->ttl_seconds, $modes['lease']->lead_minutes])->toBe(['cs2-competitive', 7200, 10])
        ->and($modes['pool']->provisioning)->toBe(Provisioning::Catalogue)
        ->and([$modes['pool']->spawnpoint_template, $modes['pool']->ttl_seconds, $modes['pool']->lead_minutes])->toBe([null, null, 20])
        ->and($modes['hand']->provisioning)->toBe(Provisioning::None)
        ->and([$modes['hand']->spawnpoint_template, $modes['hand']->ttl_seconds, $modes['hand']->lead_minutes])->toBe([null, null, null]);
});

it('requires a template, a TTL and a lead only for a Spawnpoint mode', function (): void {
    $mode = fn (array $overrides): array => ['key' => 'm', 'name' => 'M', 'teamSize' => 2, ...$overrides];

    $lease = fn (): GameInput => GameInput::validateAndCreate(['name' => 'G', 'slug' => 'g', 'engine' => 'cs2', 'modes' => [$mode(['provisioning' => 'spawnpoint'])]]);
    expect($lease)->toThrow(ValidationException::class);

    try {
        $lease();
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toEqualCanonicalizing(['modes.0.spawnpointTemplate', 'modes.0.ttlSeconds', 'modes.0.leadMinutes']);
    }

    foreach (['catalogue', 'none'] as $kind) {
        $input = GameInput::validateAndCreate(['name' => 'G', 'slug' => 'g', 'engine' => 'cs2', 'modes' => [$mode(['provisioning' => $kind])]]);

        expect($input->modes[0]->provisioning)->toBe(Provisioning::from($kind))
            ->and($input->modes[0]->spawnpointTemplate)->toBeNull();
    }

    expect(fn () => GameInput::validateAndCreate(['name' => 'G', 'slug' => 'g', 'engine' => 'cs2', 'modes' => [$mode(['provisioning' => 'cloud'])]]))
        ->toThrow(ValidationException::class);
});

it('reads a mode sent without provisioning as a lease when it names a template, as played by hand when it does not', function (): void {
    $withTemplate = GameInput::validateAndCreate(['name' => 'G', 'slug' => 'g', 'engine' => 'cs2', 'modes' => [
        ['key' => 'm', 'name' => 'M', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
    ]]);
    $without = GameInput::validateAndCreate(['name' => 'G', 'slug' => 'g', 'engine' => 'manual', 'modes' => [
        ['key' => 'm', 'name' => 'M', 'teamSize' => 2],
    ]]);

    expect($withTemplate->modes[0]->effectiveProvisioning())->toBe(Provisioning::Spawnpoint)
        ->and($without->modes[0]->effectiveProvisioning())->toBe(Provisioning::None);
});

it('refuses to switch a mode to no server while open sessions use it, and allows it once they are over', function (): void {
    $session = provisioningSession($this->game, $this->catalogueMode);
    $modes = fn (string $provisioning): array => GameMode::withoutBrandScope()->where('game_id', $this->game->id)->get()->map(fn (GameMode $mode): array => [
        'id' => (string) $mode->getKey(), 'key' => $mode->key, 'name' => $mode->name, 'teamSize' => $mode->team_size,
        'provisioning' => $mode->id === $this->catalogueMode->id ? $provisioning : $mode->provisioning->value,
        'spawnpointTemplate' => $mode->spawnpoint_template, 'ttlSeconds' => $mode->ttl_seconds, 'leadMinutes' => $mode->lead_minutes,
    ])->all();
    $save = fn (string $provisioning): Game => gameOpsDispatch(SaveGame::class, (string) $this->brand->getKey(), gameOpsGameInput(['slug' => $this->game->slug, 'engine' => 'cs2'], $modes($provisioning)), $this->game);

    expect(fn () => $save('none'))->toThrow(ValidationException::class);
    expect($this->catalogueMode->fresh()->provisioning)->toBe(Provisioning::Catalogue);

    // Another setting that still provisions is fine while sessions are open.
    $save('spawnpoint');
    expect($this->catalogueMode->fresh()->provisioning)->toBe(Provisioning::Spawnpoint);

    $session->forceFill(['state' => MatchSessionState::Ended])->save();
    $save('none');

    expect($this->catalogueMode->fresh()->provisioning)->toBe(Provisioning::None);
});

it('backfills every existing mode with a template to spawnpoint and a blank one to none, and reverses', function (): void {
    $migration = require __DIR__.'/../database/migrations/2026_11_18_100000_add_provisioning_to_game_ops_game_modes.php';
    $leased = $this->spawnpointMode;
    $blank = provisioningMode($this->game, Provisioning::Spawnpoint, ['key' => 'blank']);
    $pool = $this->catalogueMode;

    $migration->down();

    // Back at the old shape: every row has a template, a TTL and a lead.
    expect(DB::getSchemaBuilder()->hasColumn('game_ops_game_modes', 'provisioning'))->toBeFalse()
        ->and(DB::table('game_ops_game_modes')->where('id', $pool->id)->first())->toMatchObject(['spawnpoint_template' => '', 'ttl_seconds' => 7200, 'lead_minutes' => 10]);

    DB::table('game_ops_game_modes')->where('id', $blank->id)->update(['spawnpoint_template' => '']);
    $migration->up();

    expect(DB::table('game_ops_game_modes')->where('id', $leased->id)->value('provisioning'))->toBe('spawnpoint')
        ->and(DB::table('game_ops_game_modes')->where('id', $leased->id)->first())->toMatchObject(['spawnpoint_template' => 'cs2-competitive', 'ttl_seconds' => 7200, 'lead_minutes' => 10])
        ->and(DB::table('game_ops_game_modes')->where('id', $blank->id)->value('provisioning'))->toBe('none')
        // Run again over what the old shape held, the catalogue row has a blank template: it reads none.
        ->and(DB::table('game_ops_game_modes')->where('id', $pool->id)->value('provisioning'))->toBe('none');
});

// --- what the catalogue publishes --------------------------------------------

it('publishes a mode without provisioning as not automated, whatever its engine can do', function (): void {
    $none = provisioningMode($this->game, Provisioning::None, ['key' => 'hand']);
    $definition = GameEngine::Cs2->definition();

    expect($definition->capabilities($this->spawnpointMode)['automated'])->toBeTrue()
        ->and($definition->capabilities($this->catalogueMode)['automated'])->toBeTrue()
        ->and($definition->capabilities($none))->toMatchArray(['automated' => false, 'reportsResults' => false, 'sides' => 2, 'requiredAccount' => 'steam']);

    $announced = collect(CatalogueAnnouncement::of($this->game)->modes)->keyBy('key');

    expect($announced['5v5']['capabilities']['automated'])->toBeTrue()
        ->and($announced['lan']['capabilities']['automated'])->toBeTrue()
        ->and($announced['hand']['capabilities']['automated'])->toBeFalse()
        ->and($announced['hand']['capabilities']['reportsResults'])->toBeFalse();
});

it('opens no session for a match of a mode without provisioning, and retracts one it had', function (): void {
    Event::fake([MatchCancelled::class]);
    $none = provisioningMode($this->game, Provisioning::None, ['key' => 'hand']);

    event(gameOpsScheduled($this->brand->id, $this->game, $none));

    expect(MatchSession::withoutBrandScope()->count())->toBe(0);

    // The same match was a session while its mode still provisioned.
    $scheduled = gameOpsScheduled($this->brand->id, $this->game, $this->catalogueMode);
    event($scheduled);
    expect(MatchSession::withoutBrandScope()->count())->toBe(1);

    $this->catalogueMode->forceFill(['provisioning' => Provisioning::None])->save();
    event(gameOpsScheduled($this->brand->id, $this->game, $this->catalogueMode, ['matchId' => $scheduled->matchId]));

    expect(MatchSession::withoutBrandScope()->sole()->state)->toBe(MatchSessionState::Cancelled);
});

// --- the lead tick ------------------------------------------------------------

it('never starts a mode without provisioning, and starts a catalogue mode at the default lead', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    provisioningServer();
    $none = provisioningMode($this->game, Provisioning::None, ['key' => 'hand', 'lead_minutes' => 30]);
    $hand = provisioningSession($this->game, $none, ['scheduled_at' => now()->addMinutes(1)]);
    $early = provisioningSession($this->game, $this->catalogueMode, ['scheduled_at' => now()->addMinutes(11)]);
    $due = provisioningSession($this->game, $this->catalogueMode, ['scheduled_at' => now()->addMinutes(9)]);

    $this->artisan('game-ops:tick')->assertSuccessful();

    expect($hand->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($early->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($due->refresh()->state)->toBe(MatchSessionState::Configuring);
});

it('leaves a catalogue match waiting while every server is taken and starts it the minute one is free', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    $server = provisioningServer();
    $first = provisioningSession($this->game, $this->catalogueMode, ['scheduled_at' => now()->addMinutes(2)]);
    $second = provisioningSession($this->game, $this->catalogueMode, ['scheduled_at' => now()->addMinutes(3)]);

    $this->artisan('game-ops:tick')->assertSuccessful();

    // Oldest first: the earlier match took the only server.
    expect($first->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($second->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and(Deployment::withoutBrandScope()->where('match_session_id', $second->id)->count())->toBe(0);

    $this->artisan('game-ops:tick')->assertSuccessful();
    expect($second->refresh()->state)->toBe(MatchSessionState::Waiting);

    gameOpsDispatch(ReleaseDeployment::class, $first->currentDeployment());
    $this->artisan('game-ops:tick')->assertSuccessful();

    expect($second->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($second->currentDeployment()?->static_server_id)->toBe((string) $server->getKey());
    Queue::assertNotPushed(RequestLease::class);
});

// --- the catalogue provider -----------------------------------------------------

it('claims a free catalogue server for the match and sends it to configuring, without asking Spawnpoint', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    $server = provisioningServer(['name' => 'Hall A', 'tv_port' => 27020]);
    $session = provisioningSession($this->game, $this->catalogueMode);

    $deployment = gameOpsDispatch(AcquireServer::class, $session);

    expect($deployment->provider)->toBe(DeploymentProvider::Catalogue)
        ->and($deployment->state)->toBe(DeploymentState::Ready)
        ->and($deployment->lease_id)->toBeNull()
        ->and($deployment->static_server_id)->toBe((string) $server->getKey())
        ->and([$deployment->host, $deployment->port, $deployment->tv_port])->toBe(['10.99.1.5', 27015, 27020])
        ->and($deployment->manual_secrets)->toBe(['rcon_password' => 'static-rcon-secret', 'server_password' => 'static-join-secret'])
        ->and($session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($this->provider->acquired)->toBe([]);
    Queue::assertPushed(ConfigureMatch::class, fn (ConfigureMatch $job): bool => $job->sessionId === $session->id && ! str_contains(serialize($job), 'static-rcon-secret'));
    Queue::assertNotPushed(RequestLease::class);
    expect(DB::table('audit_log_entries')->where('action', 'game-ops.session-server-requested')->count())->toBe(1);
});

it('lets the second match wait while the only server is held, and gives it the server when the first one ends', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    $server = provisioningServer();
    $first = provisioningSession($this->game, $this->catalogueMode);
    $second = provisioningSession($this->game, $this->catalogueMode);

    $held = gameOpsDispatch(AcquireServer::class, $first);

    $refusal = null;

    try {
        gameOpsDispatch(AcquireServer::class, $second);
    } catch (ServerPoolBusy $exception) {
        $refusal = $exception;
    }

    // Refused as a validation error, and nothing about the waiting match changed.
    expect($refusal)->toBeInstanceOf(ValidationException::class)
        ->and($refusal?->errors())->toHaveKey('server')
        ->and($second->refresh()->state)->toBe(MatchSessionState::Waiting)
        ->and($second->attempt)->toBe(1)
        ->and(Deployment::withoutBrandScope()->where('match_session_id', $second->id)->count())->toBe(0);

    gameOpsDispatch(ReleaseDeployment::class, $held);

    expect($held->refresh()->state)->toBe(DeploymentState::Released)
        ->and(DB::table('game_ops_deployments')->where('id', $held->id)->value('manual_secrets'))->toBeNull();

    $claimed = gameOpsDispatch(AcquireServer::class, $second);

    expect($claimed->static_server_id)->toBe((string) $server->getKey())
        ->and($second->refresh()->state)->toBe(MatchSessionState::Configuring);
});

it('also treats a server the desk attached as taken', function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class, RequestLease::class]);
    $server = provisioningServer();
    $holder = provisioningSession($this->game, $this->spawnpointMode);
    gameOpsDispatch(AttachManualServer::class, $holder, null, (string) $server->getKey());

    expect(fn () => gameOpsDispatch(AcquireServer::class, provisioningSession($this->game, $this->catalogueMode)))
        ->toThrow(ServerPoolBusy::class);
});

it('offers only servers the desk picker would offer, with an RCON password, of the right event', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    $other = Game::factory()->create(['engine' => GameEngine::Cs2]);
    $eventId = (string) Str::ulid();

    // None of these may be claimed.
    provisioningServer(['name' => 'A disabled'])->forceFill(['is_enabled' => false])->save();
    provisioningServer(['name' => 'B minecraft', 'kind' => 'minecraft_java']);
    provisioningServer(['name' => 'C fun'])->forceFill(['is_fun_server' => true])->save();
    provisioningServer(['name' => 'D other game', 'game_id' => $other->id]);
    provisioningServer(['name' => 'E no rcon', 'secrets' => ['server_password' => 'join-only']]);
    provisioningAssign(provisioningServer(['name' => 'F other event']), (string) Str::ulid());

    $session = provisioningSession($this->game, $this->catalogueMode, ['event_id' => $eventId]);

    expect(fn () => gameOpsDispatch(AcquireServer::class, $session))->toThrow(ServerPoolBusy::class);

    // An unassigned server and one assigned to this event: the event's own first.
    $unassigned = provisioningServer(['name' => 'G unassigned']);
    $assigned = provisioningServer(['name' => 'H assigned']);
    provisioningAssign($assigned, $eventId);

    expect(gameOpsDispatch(AcquireServer::class, $session)->static_server_id)->toBe((string) $assigned->getKey());

    $next = provisioningSession($this->game, $this->catalogueMode, ['event_id' => $eventId]);

    expect(gameOpsDispatch(AcquireServer::class, $next)->static_server_id)->toBe((string) $unassigned->getKey());
});

it('refuses a start for a mode without provisioning', function (): void {
    $none = provisioningMode($this->game, Provisioning::None, ['key' => 'hand']);
    $session = provisioningSession($this->game, $none);

    expect(fn () => gameOpsDispatch(AcquireServer::class, $session))->toThrow(ValidationException::class);
    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting);
});

it('still leases through Spawnpoint for a Spawnpoint mode, as before', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    provisioningServer();
    $session = provisioningSession($this->game, $this->spawnpointMode);

    $deployment = gameOpsDispatch(AcquireServer::class, $session);

    expect($deployment->provider)->toBe(DeploymentProvider::Spawnpoint)
        ->and($deployment->state)->toBe(DeploymentState::Requested)
        ->and($deployment->static_server_id)->toBeNull()
        ->and($session->refresh()->state)->toBe(MatchSessionState::Provisioning);
    Queue::assertPushed(RequestLease::class, fn (RequestLease $job): bool => $job->deploymentId === $deployment->id);
    Queue::assertNotPushed(ConfigureMatch::class);
});

it('configures the match on the claimed server with its own secrets and goes live', function (): void {
    Queue::fake([ConfigureMatch::class]);
    provisioningServer(['name' => 'Hall A', 'tv_port' => 27020]);
    $session = provisioningSession($this->game, $this->catalogueMode);
    gameOpsLinkRosters($session);
    $deployment = gameOpsDispatch(AcquireServer::class, $session);

    (new ConfigureMatch($session->id))->handle(app(ActionDispatcher::class), app(ServerProviders::class), app(MatchHandlerResolver::class));

    expect($session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($deployment->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($this->handler->configured)->toHaveCount(1)
        ->and($this->handler->configured[0]['server']->host)->toBe('10.99.1.5')
        ->and($this->handler->configured[0]['rconPassword'])->toBe('static-rcon-secret')
        ->and($this->provider->credentialCalls)->toBe([]);
});

// --- the places that used to branch on Manual -----------------------------------

it('gives a server held as a row back at once, whichever way it came', function (string $provider): void {
    Queue::fake([ReleaseLease::class]);
    $session = provisioningSession($this->game, $this->catalogueMode);
    $deployment = Deployment::factory()->manual()->create([
        'match_session_id' => $session->id,
        'provider' => $provider,
        // Even a stray lease id must not turn a held server into a lease.
        'lease_id' => 'lease-0123456789abcdef',
    ]);

    gameOpsDispatch(ReleaseDeployment::class, $deployment);

    expect($deployment->refresh()->state)->toBe(DeploymentState::Released)
        ->and($deployment->manual_secrets)->toBeNull();
    Queue::assertNotPushed(ReleaseLease::class);
})->with(['desk-attached' => ['manual'], 'claimed from the catalogue' => ['catalogue']]);

it('reads no lease phase for a server held as a row', function (string $provider): void {
    Queue::fake();
    $session = provisioningSession($this->game, $this->catalogueMode, ['state' => MatchSessionState::Live, 'handler_match_id' => 'tmt-1', 'live_at' => now()]);
    $deployment = Deployment::factory()->manual()->create(['match_session_id' => $session->id, 'provider' => $provider, 'state' => DeploymentState::InUse]);

    gameOpsDispatch(ApplyLeasePhase::class, $deployment, FakeServerProvider::pendingLease('lease-0123456789abcdef'));
    gameOpsDispatch(ApplyLeasePhase::class, $deployment, null);
    gameOpsDispatch(RecordLeaseMiss::class, $deployment);
    gameOpsDispatch(RecordLeaseMiss::class, $deployment);
    (new HandleLeaseChanged($deployment->id))->handle(app(ActionDispatcher::class), app(ServerProviders::class));
    $this->artisan('game-ops:reconcile')->assertSuccessful();

    expect($deployment->refresh()->state)->toBe(DeploymentState::InUse)
        ->and($deployment->lease_misses)->toBe(0)
        ->and($session->refresh()->state)->toBe(MatchSessionState::Live)
        ->and($this->provider->statusCalls)->toBe([]);
})->with(['desk-attached' => ['manual'], 'claimed from the catalogue' => ['catalogue']]);

it('picks the provider of a deployment from its origin, bound to its brand', function (): void {
    $providers = app(ServerProviders::class);

    foreach (DeploymentProvider::cases() as $origin) {
        $provider = $providers->for($origin, (string) $this->brand->getKey());

        expect($provider->kind())->toBe($origin)
            ->and($provider->holdsLeases())->toBe($origin->holdsLeases());
    }

    expect($providers->for(DeploymentProvider::Spawnpoint, 'b'))->toBeInstanceOf(SpawnpointProvider::class)
        ->and($providers->for(DeploymentProvider::Catalogue, 'b'))->toBeInstanceOf(CatalogueServerProvider::class)
        ->and($providers->for(DeploymentProvider::Manual, 'b'))->toBeInstanceOf(ManualServerProvider::class)
        ->and(DeploymentProvider::leaseProviders())->toBe(['spawnpoint']);
});

it('answers a brand without a Spawnpoint connection with the words the jobs always used', function (): void {
    DB::table('game_ops_connections')->where('kind', 'spawnpoint')->delete();
    $session = provisioningSession($this->game, $this->spawnpointMode);
    $deployment = Deployment::factory()->create(['match_session_id' => $session->id]);

    expect(fn () => app(ServerProviders::class)->forDeployment($deployment)->status($deployment))
        ->toThrow(ProviderMisconfigured::class, 'No Spawnpoint connection is configured for this brand.');
});

it('does not ask for another lease when a server held as a row fails to allocate', function (): void {
    Queue::fake([RequestLease::class]);
    $session = provisioningSession($this->game, $this->catalogueMode, ['state' => MatchSessionState::Provisioning]);
    $deployment = Deployment::factory()->manual()->create(['match_session_id' => $session->id, 'provider' => 'catalogue', 'state' => DeploymentState::Requested]);

    gameOpsDispatch(RecordAllocationFailed::class, $deployment, 'No server.');

    Queue::assertNotPushed(RequestLease::class);
    expect($session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($session->failure_reason)->toBe(FailureReason::ProvisioningFailed);
});

// --- Retry keeps a server that is not a lease -------------------------------------

it('keeps a server the desk attached when it retries, and sets the match up on it again', function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class, RequestLease::class, ReleaseLease::class]);
    $session = provisioningSession($this->game, $this->spawnpointMode, [
        'state' => MatchSessionState::Failed,
        'failure_reason' => FailureReason::ConfigureFailed,
        'failure_detail' => 'TMT2 said no.',
        'failed_at' => now(),
        'handler_match_id' => 'tmt-old',
        'attempt' => 2,
    ]);
    $deployment = Deployment::factory()->manual()->create(['match_session_id' => $session->id, 'static_server_id' => provisioningServer()->getKey()]);

    $returned = gameOpsDispatch(RetrySession::class, $session);

    expect($returned->is($deployment))->toBeTrue()
        ->and($deployment->refresh()->state)->toBe(DeploymentState::Ready)
        ->and($deployment->manual_secrets)->not->toBeNull()
        ->and($session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($session->attempt)->toBe(3)
        ->and([$session->handler_match_id, $session->failure_reason, $session->failure_detail, $session->failed_at])->toBe([null, null, null, null])
        ->and(Deployment::withoutBrandScope()->where('match_session_id', $session->id)->count())->toBe(1)
        ->and($this->provider->acquired)->toBe([])
        ->and($this->provider->released)->toBe([]);
    Queue::assertPushed(ConfigureMatch::class, 1);
    Queue::assertPushed(AbortHandlerMatch::class, fn (AbortHandlerMatch $job): bool => $job->handlerMatchId === 'tmt-old');
    Queue::assertNotPushed(RequestLease::class);
    expect(DB::table('audit_log_entries')->where('action', 'game-ops.session-retried')->count())->toBe(1);
});

it('keeps a catalogue server a lost match ran on when it retries', function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class, RequestLease::class]);
    $server = provisioningServer();
    $session = provisioningSession($this->game, $this->catalogueMode, ['scheduled_at' => now()->subMinute()]);
    $held = gameOpsDispatch(AcquireServer::class, $session);
    $held->forceFill(['state' => DeploymentState::InUse])->save();
    $session->forceFill(['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::HandlerLost, 'failed_at' => now(), 'handler_match_id' => 'tmt-lost', 'live_at' => now()->subMinutes(5)])->save();

    gameOpsDispatch(RetrySession::class, $session);

    expect($held->refresh()->state)->toBe(DeploymentState::Ready)
        ->and($held->static_server_id)->toBe((string) $server->getKey())
        ->and($session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and(Deployment::withoutBrandScope()->where('match_session_id', $session->id)->count())->toBe(1);
    Queue::assertPushed(AbortHandlerMatch::class, 1);
    Queue::assertNotPushed(RequestLease::class);
});

it('still returns a lease and asks again when it retries a Spawnpoint session', function (): void {
    Queue::fake([ConfigureMatch::class, RequestLease::class, ReleaseLease::class]);
    $session = provisioningSession($this->game, $this->spawnpointMode, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ConfigureFailed, 'failed_at' => now(), 'attempt' => 1]);
    $lease = Deployment::factory()->ready()->create(['match_session_id' => $session->id, 'attempt' => 1]);

    $next = gameOpsDispatch(RetrySession::class, $session);

    expect($next->provider)->toBe(DeploymentProvider::Spawnpoint)
        ->and($next->state)->toBe(DeploymentState::Requested)
        ->and($lease->refresh()->state)->toBe(DeploymentState::Releasing)
        ->and($session->refresh()->state)->toBe(MatchSessionState::Provisioning)
        ->and($session->attempt)->toBe(2);
    Queue::assertPushed(ReleaseLease::class, 1);
    Queue::assertPushed(RequestLease::class, 1);
    Queue::assertNotPushed(ConfigureMatch::class);
});

it('retries a catalogue match that holds no server by claiming one, or changes nothing when none is free', function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class, RequestLease::class]);
    $server = provisioningServer();
    $session = provisioningSession($this->game, $this->catalogueMode, ['state' => MatchSessionState::Failed, 'failure_reason' => FailureReason::ServerLost, 'failed_at' => now(), 'attempt' => 1]);
    Deployment::factory()->manual()->create(['match_session_id' => $session->id, 'provider' => 'catalogue', 'state' => DeploymentState::Failed]);
    $holder = provisioningSession($this->game, $this->catalogueMode);
    $held = gameOpsDispatch(AcquireServer::class, $holder);

    expect(fn () => gameOpsDispatch(RetrySession::class, $session))->toThrow(ServerPoolBusy::class);
    expect($session->refresh()->state)->toBe(MatchSessionState::Failed)
        ->and($session->attempt)->toBe(1);

    gameOpsDispatch(ReleaseDeployment::class, $held);
    $claimed = gameOpsDispatch(RetrySession::class, $session);

    expect($claimed->static_server_id)->toBe((string) $server->getKey())
        ->and($session->refresh()->state)->toBe(MatchSessionState::Configuring)
        ->and($session->attempt)->toBe(2);
});

// --- the token API -----------------------------------------------------------------

it('answers a start for a catalogue match with no free server as a refused request, and with the server when there is one', function (): void {
    [$operator, , $secret] = apiTokenFor(['game-ops.view-sessions', 'game-ops.operate-sessions']);
    $this->brand->forceFill(['operator_id' => $operator->getKey(), 'slug' => 'sxlan'])->save();
    Queue::fake([ConfigureMatch::class, RequestLease::class]);
    $session = provisioningSession($this->game, $this->catalogueMode);
    $path = "brands/sxlan/sessions/{$session->getKey()}:start";

    $this->postJson(apiUrl($path), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors('server');
    expect($session->refresh()->state)->toBe(MatchSessionState::Waiting);

    provisioningServer();

    $this->postJson(apiUrl($path), [], apiHeaders($secret))->assertOk()
        ->assertJsonPath('data.state', 'configuring')->assertJsonPath('data.deployments.0.provider', 'catalogue')->assertJsonPath('data.deployments.0.state', 'ready');
});
