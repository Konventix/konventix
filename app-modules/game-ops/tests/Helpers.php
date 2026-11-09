<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\StaticServerInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\GameEngine;
use Konventix\GameOps\Enums\Permission as GameOpsPermission;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Matches\Testing\FakeMatchHandler;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\Rcon\RconClient;
use Konventix\GameOps\Servers\Rcon\RconFailed;
use Konventix\GameOps\Servers\ServerProviderResolver;
use Konventix\GameOps\Servers\Testing\FakeServerProvider;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;
use Spatie\Permission\PermissionRegistrar;

/*
 * GameOps' shared test helpers. Here rather than in a *Test.php because more
 * than one file calls them, and under `--parallel` a worker loads only the
 * test files it was handed (.ai/rules/tests.md). Prefixed `gameOps`: helper
 * names are process-global across every module's tests.
 *
 * Created once in slice 1 and only ever appended to: a redeclared name is a
 * fatal error in every worker.
 */

/**
 * The operator that owns `$brand`, given an admin host and an operator-level
 * console user holding the given capabilities — `sponsoringConsoleOperator()`'s
 * shape, with every GameOps capability as the default. The host is distinct
 * from every other module's: `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function gameOpsConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.game-ops.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (GameOpsPermission $case): string => $case->value, GameOpsPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    // One role per permission set, reused on a second call, so tests that
    // need two console users (an operator and a viewer) never trip the
    // role's unique index.
    sort($permissions);
    $role = Role::query()->firstOrCreate([
        'name' => 'GameOps Admin '.substr(md5(implode(',', $permissions)), 0, 8),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->syncPermissions($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * A valid game form — Counter-Strike 2 with a competitive and a wingman
 * mode — with any field overridden, or with `$modes` instead of the two.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<array<string, mixed>>|null  $modes
 */
function gameOpsGameInput(array $overrides = [], ?array $modes = null): GameInput
{
    return GameInput::from([
        'name' => 'Counter-Strike 2',
        'slug' => 'cs2',
        'engine' => 'cs2',
        'iconMediaId' => null,
        'isActive' => true,
        'modes' => $modes ?? [
            ['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'spawnpointTemplate' => 'cs2-competitive', 'ttlSeconds' => 7200, 'leadMinutes' => 10],
            ['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'spawnpointTemplate' => 'cs2-wingman', 'ttlSeconds' => 3600, 'leadMinutes' => 10],
        ],
        ...$overrides,
    ]);
}

/**
 * The console tests' usual footing: `$brand` with `game-ops` switched on,
 * its operator on the admin host `admin.game-ops.test`, and an operator-level
 * console user holding `$permissions` (every GameOps capability by default).
 * Create the brand's rows **before** the first admin-host request, which
 * resolves no brand (.ai/rules/tests.md).
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User, 2: Brand}
 */
function gameOpsConsole(Brand $brand, ?array $permissions = null): array
{
    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('game-ops'));

    [$operator, $admin] = gameOpsConsoleOperator($brand, $permissions);

    return [$operator, $admin, $brand];
}

/**
 * Installs a fresh `FakeServerProvider` for every connection and returns it.
 */
function gameOpsFakeProvider(): FakeServerProvider
{
    $fake = new FakeServerProvider;
    app()->instance(ServerProviderResolver::class, ServerProviderResolver::using($fake));

    return $fake;
}

/**
 * Installs a fresh `FakeMatchHandler` for every engine and returns it.
 */
function gameOpsFakeHandler(): FakeMatchHandler
{
    $fake = new FakeMatchHandler;
    app()->instance(MatchHandlerResolver::class, MatchHandlerResolver::using($fake));

    return $fake;
}

/**
 * A CS2 game with a `5v5` mode and both connections for the brand in
 * context: what every session test needs before a match is announced.
 *
 * @return array{game: Game, mode: GameMode}
 */
function gameOpsStage(): array
{
    $game = Game::factory()->create(['engine' => GameEngine::Cs2, 'is_active' => true]);
    $mode = GameMode::factory()->create([
        'game_id' => $game->id,
        'key' => '5v5',
        'spawnpoint_template' => 'cs2-competitive',
        'ttl_seconds' => 7200,
        'lead_minutes' => 10,
    ]);

    GameOpsConnection::factory()->create([
        'kind' => ConnectionKind::Spawnpoint,
        'base_url' => 'https://spawnpoint-api-dev.example.org',
        'secrets' => [
            'token_url' => 'https://idp.example.test/application/o/token/',
            'client_id' => 'client',
            'username' => 'spawnpoint-konventix',
            'password' => 'app-password',
            'webhook_hmac' => 'example-secret',
        ],
    ]);

    GameOpsConnection::factory()->create([
        'kind' => ConnectionKind::Tmt2,
        'base_url' => 'http://tmt2.cs2.svc.cluster.local:8080',
        'secrets' => ['token' => 'tmt2-token', 'webhook_base_url' => 'http://konventix-web.konventix.svc.cluster.local:8000'],
    ]);

    return ['game' => $game, 'mode' => $mode];
}

/**
 * A `MatchScheduled` for `$mode` in an hour: two sides of two players, best
 * of one over a seven-map pool. Named overrides replace any argument.
 *
 * @param  array<string, mixed>  $overrides
 */
function gameOpsScheduled(string $brandId, Game $game, GameMode $mode, array $overrides = []): MatchScheduled
{
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();

    return new MatchScheduled(...[
        'matchId' => (string) Str::ulid(),
        'competitionId' => (string) Str::ulid(),
        'eventId' => (string) Str::ulid(),
        'brandId' => $brandId,
        'gameId' => (string) $game->id,
        'gameMode' => $mode->key,
        'round' => 1,
        'scheduledAt' => now()->addHour()->toIso8601String(),
        'entrantIds' => [$a, $b],
        'memberUserIds' => [$a => [(string) Str::ulid(), (string) Str::ulid()], $b => [(string) Str::ulid(), (string) Str::ulid()]],
        'bestOf' => 1,
        'mapPool' => ['de_ancient', 'de_anubis', 'de_dust2', 'de_inferno', 'de_mirage', 'de_nuke', 'de_train'],
        'entrantNames' => [$a => 'Team Alpha', $b => 'Team Beta'],
        ...$overrides,
    ]);
}

function gameOpsLinkSteam(string $userId, string $steamId): PlayerGameAccount
{
    return PlayerGameAccount::factory()->create([
        'user_id' => $userId,
        'provider' => 'steam',
        'provider_user_id' => $steamId,
        'linked_at' => now(),
    ]);
}

/**
 * Links a Steam account for every roster member of the session, numbered
 * from 76561198000000001 in roster order.
 */
function gameOpsLinkRosters(MatchSession $session): void
{
    $n = 1;

    foreach ($session->memberUserIds() as $userId) {
        gameOpsLinkSteam($userId, (string) (76561198000000000 + $n++));
    }
}

/**
 * Runs an authorizing GameOps action the way jobs do: through the
 * dispatcher, as a named system actor.
 */
function gameOpsDispatch(string $action, mixed ...$arguments): mixed
{
    return app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))->dispatch($action, ...$arguments);
}

/**
 * The development instance's base URL, one of the servers the vendored
 * contract (0.2.2) lists. The validator matches a request's URL against
 * the contract's `servers`, so a base URL outside that list (e.g. the old
 * in-cluster Service) would make every request "path not found".
 */
const SPAWNPOINT_TEST_BASE_URL = 'https://spawnpoint-api-dev.example.org';

const SPAWNPOINT_TEST_TOKEN_URL = 'https://idp.example.test/application/o/token/';

/**
 * A brand's Spawnpoint connection with every secret set. `$secrets`
 * overrides single keys; pass `['webhook_hmac' => null]` to drop one.
 *
 * @param  array<string, string|null>  $secrets
 */
function spawnpointConnection(Brand $brand, array $secrets = [], string $baseUrl = SPAWNPOINT_TEST_BASE_URL): GameOpsConnection
{
    /** @var GameOpsConnection */
    return GameOpsConnection::factory()->create([
        'brand_id' => $brand->getKey(),
        'kind' => ConnectionKind::Spawnpoint,
        'base_url' => $baseUrl,
        'secrets' => array_filter([
            'token_url' => SPAWNPOINT_TEST_TOKEN_URL,
            'client_id' => 'spawnpoint-client-id',
            'username' => 'spawnpoint-konventix',
            'password' => 'app-password-secret',
            'webhook_hmac' => 'webhook-secret-'.$brand->getKey(),
            ...$secrets,
        ], static fn (?string $value): bool => $value !== null),
    ]);
}

/**
 * Authentik's token endpoint, answering a fresh token per call
 * (`token-1`, `token-2`, …) so a test can tell a cached token from a
 * refetched one.
 */
function spawnpointFakeAuthentik(int $expiresIn = 300): Closure
{
    $issued = 0;

    return static function () use (&$issued, $expiresIn): PromiseInterface {
        $issued++;

        return Http::response([
            'access_token' => 'token-'.$issued,
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
        ]);
    };
}

/**
 * An RFC 9457 problem as Spawnpoint sends it. The body is a pre-encoded
 * string on purpose: `Http::response()` forces `application/json` on an
 * array body, and the contract declares `application/problem+json`.
 *
 * @param  array<string, mixed>  $extra
 * @param  array<string, string>  $headers
 */
function spawnpointProblemResponse(int $status, string $name, string $title, array $extra = [], array $headers = []): PromiseInterface
{
    return Http::response(json_encode([
        'type' => $name === 'about:blank' ? 'about:blank' : 'https://spawnpoint.sxcs.de/problems/'.$name,
        'title' => $title,
        'status' => $status,
        ...$extra,
    ], JSON_THROW_ON_ERROR), $status, ['Content-Type' => 'application/problem+json', ...$headers]);
}

/**
 * A lease body in the contract's shape. Ready-or-later phases carry an
 * endpoint, a build and the allocation times, exactly as the contract's
 * examples do.
 *
 * @param  array<string, string>  $labels
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function spawnpointLeaseJson(string $id, string $phase, array $labels = [], array $extra = []): array
{
    $allocated = in_array($phase, ['Ready', 'Released', 'Expired'], true);

    return [
        'id' => $id,
        'template' => 'cs2-competitive',
        'phase' => $phase,
        'labels' => $labels === [] ? (object) [] : $labels,
        'ttlSeconds' => 7200,
        'createdAt' => '2026-10-04T17:59:58Z',
        ...($allocated ? [
            'build' => 'cs2-12345678',
            'endpoint' => ['host' => '10.99.142.111', 'port' => 27015, 'tvPort' => 27020],
            'allocatedAt' => '2026-10-04T18:00:00Z',
            'expiresAt' => '2026-10-04T20:00:00Z',
        ] : []),
        ...$extra,
    ];
}

/**
 * Validates every recorded `/v1` request against the vendored contract,
 * and every response against the operation it answered (guide §2,
 * "Contract tests"). Authentik's token calls are not part of the
 * contract and are skipped. Returns how many exchanges were checked, so
 * a test can assert it checked something.
 */
function spawnpointAssertContract(): int
{
    $builder = (new ValidatorBuilder)->fromYamlFile(__DIR__.'/Fixtures/spawnpoint/spawnpoint.yaml');
    $requests = $builder->getRequestValidator();
    $responses = $builder->getResponseValidator();
    $checked = 0;

    /** @var array{0: HttpRequest, 1: HttpResponse|null} $exchange */
    foreach (Http::recorded() as $exchange) {
        [$request, $response] = $exchange;

        if (! str_contains($request->url(), '/v1/')) {
            continue;
        }

        $operation = $requests->validate($request->toPsrRequest());

        if ($response !== null) {
            $responses->validate($operation, $response->toPsrResponse());
        }

        $checked++;
    }

    return $checked;
}

/** `sha256=` + lowercase hex HMAC-SHA256 of the raw body (guide §6). */
function spawnpointSign(string $raw, string $secret): string
{
    return 'sha256='.hash_hmac('sha256', $raw, $secret);
}

/** Posts a raw webhook body exactly as Spawnpoint does. */
function spawnpointPostWebhook(string $raw, ?string $signature, ?string $eventId = null): TestResponse
{
    return test()->call('POST', '/api/game-ops/webhooks/spawnpoint', server: array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SPAWNPOINT_SIGNATURE' => $signature,
        'HTTP_X_SPAWNPOINT_EVENT_ID' => $eventId,
    ], static fn (?string $value): bool => $value !== null), content: $raw);
}

/**
 * A TMT2 fixture from `tests/Fixtures/tmt2/`, decoded, with its
 * `__PLACEHOLDERS__` replaced. Fixtures follow TMT2's OpenAPI 2.0.0 schemas
 * (`IMatch`, `MatchEndEvent`, `MapEndEvent`, `RoundEndEvent`, `ChatEvent`).
 *
 * @param  array<string, string>  $replace  e.g. ['__SESSION__' => $session->id]
 * @return array<string, mixed>
 */
function gameOpsTmt2Fixture(string $name, array $replace = []): array
{
    $raw = (string) file_get_contents(__DIR__.'/Fixtures/tmt2/'.$name.'.json');

    /** @var array<string, mixed> */
    return json_decode(strtr($raw, $replace), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * A brand's TMT2 connection as the console saves it (spec §4.2): the
 * in-cluster TMT2 Service (`http://tmt2.cs2.svc.cluster.local:8080`; the
 * internal ingress `https://tmt.example.org` works the same), a bearer
 * token, and the URL TMT2 posts back to.
 *
 * @param  array<string, mixed>  $overrides
 */
function gameOpsTmt2Connection(array $overrides = []): GameOpsConnection
{
    return GameOpsConnection::factory()->create([
        'kind' => ConnectionKind::Tmt2,
        'base_url' => 'http://tmt2.cs2.svc.cluster.local:8080',
        'secrets' => [
            'token' => 'tmt2-test-token',
            'webhook_base_url' => 'http://konventix-web.konventix.svc.cluster.local:8000',
        ],
        ...$overrides,
    ]);
}

/** Everything in the shared Prometheus registry, rendered as the exposition text. */
function gameOpsMetricsRendered(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

/**
 * A valid catalogue-server form (B12) with any field overridden. Both
 * secrets are typed, the way a first save sends them.
 *
 * @param  array<string, mixed>  $overrides
 */
function gameOpsStaticServerInput(array $overrides = []): StaticServerInput
{
    return StaticServerInput::from([
        'name' => 'Hall A',
        'gameId' => null,
        'host' => '10.99.1.5',
        'port' => 27015,
        'tvPort' => 27020,
        'rconPassword' => 'rcon-secret-1',
        'serverPassword' => 'join-secret-1',
        'notes' => 'Behind the stage',
        ...$overrides,
    ]);
}

/**
 * A waiting session of `$game` with named sides (the label the catalogue
 * names a holder by is "<side A> vs <side B>"). The factory creates the
 * game's mode. Needs the brand in context.
 *
 * @param  array<string, mixed>  $attributes
 */
function gameOpsNamedSession(Game $game, string $sideA = 'Team Alpha', string $sideB = 'Team Beta', array $attributes = []): MatchSession
{
    return MatchSession::factory()->create([
        'game_id' => $game->getKey(),
        'sides' => [
            ['entrant_id' => (string) Str::ulid(), 'name' => $sideA, 'member_user_ids' => []],
            ['entrant_id' => (string) Str::ulid(), 'name' => $sideB, 'member_user_ids' => []],
        ],
        ...$attributes,
    ]);
}

/**
 * A manual deployment of `$session` that holds the catalogue server `$server`
 * (ready unless said otherwise), without going through `AttachManualServer`.
 */
function gameOpsBookStaticServer(StaticServer $server, MatchSession $session, DeploymentState $state = DeploymentState::Ready): Deployment
{
    return Deployment::factory()->manual()->create([
        'match_session_id' => $session->getKey(),
        'state' => $state,
        'static_server_id' => $server->getKey(),
        'host' => $server->host,
        'port' => $server->port,
    ]);
}

/**
 * Validates every recorded TMT2 rcon call against the vendored TMT2
 * OpenAPI 2.0.0 (`tests/Fixtures/tmt2/tmt2-backend.json`, copied from
 * LanCore's `docs/tmt2-backend.json`), request and response. Its only server
 * is `/`, which the validator matches on any host. Returns how many
 * exchanges were checked.
 */
function gameOpsTmt2AssertContract(): int
{
    $builder = (new ValidatorBuilder)->fromJsonFile(__DIR__.'/Fixtures/tmt2/tmt2-backend.json');
    $requests = $builder->getRequestValidator();
    $responses = $builder->getResponseValidator();
    $checked = 0;

    /** @var array{0: HttpRequest, 1: HttpResponse|null} $exchange */
    foreach (Http::recorded() as $exchange) {
        [$request, $response] = $exchange;

        if (! str_contains($request->url(), '/server/rcon')) {
            continue;
        }

        $operation = $requests->validate($request->toPsrRequest());

        if ($response !== null) {
            $responses->validate($operation, $response->toPsrResponse());
        }

        $checked++;
    }

    return $checked;
}

/**
 * Starts a fake game server (`Fixtures/fake-game-server.php`, a child process
 * on 127.0.0.1) and returns its port. Stopped by `gameOpsStopFakeGameServers()`.
 */
function gameOpsFakeGameServer(string $transport, string $mode): int
{
    static $registered = false;

    $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/fake-game-server.php', $transport, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process))->toBeTrue();
    $GLOBALS['gameOpsFakeGameServers'][] = $process;

    if (! $registered) {
        $registered = true;
        register_shutdown_function('gameOpsStopFakeGameServers');
    }

    $port = (int) trim((string) fgets($pipes[1]));
    expect($port)->toBeGreaterThan(0);

    return $port;
}

function gameOpsStopFakeGameServers(): void
{
    foreach ($GLOBALS['gameOpsFakeGameServers'] ?? [] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }

    $GLOBALS['gameOpsFakeGameServers'] = [];
}

/** A port nothing listens on. */
function gameOpsClosedPort(string $transport): int
{
    $socket = stream_socket_server($transport.'://127.0.0.1:0', $errno, $error, $transport === 'udp' ? STREAM_SERVER_BIND : STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
    $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    return $port;
}

/** A recording `RconClient` bound for the test; `$fail` makes every call throw. */
function gameOpsFakeRcon(): object
{
    $fake = new class implements RconClient
    {
        /** @var list<array{host: string, port: int, password: string, command: string}> */
        public array $calls = [];

        public bool $fail = false;

        public function run(string $host, int $port, string $password, string $command): string
        {
            if ($this->fail) {
                throw new RconFailed('down');
            }

            $this->calls[] = compact('host', 'port', 'password', 'command');

            return '';
        }
    };

    app()->instance(RconClient::class, $fake);

    return $fake;
}
