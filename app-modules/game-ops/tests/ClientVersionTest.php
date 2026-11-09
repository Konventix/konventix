<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\GameOps\Actions\SaveGame;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Data\GameInput;
use Konventix\GameOps\Data\ServerStatusData;
use Konventix\GameOps\Data\StaticServerRowData;
use Konventix\GameOps\Enums\ClientVersionMode;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\GameOps\Servers\ClientVersion;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * The client version players need (D-GOP-26, #760): per game, overridden per
 * server, "latest" as the default and a choice of its own. One value object
 * works out the effective version; players see only a specific one; the
 * console flags a Minecraft server that reports another one. Helper names are
 * prefixed `clientVersion`.
 */
it('works out the effective version: the server override, else the game, else latest', function (): void {
    expect(ClientVersion::resolve(ClientVersionMode::Game, null, null)->specific())->toBeNull()
        ->and(ClientVersion::resolve(ClientVersionMode::Game, 'ignored', '26.3')->specific())->toBe('26.3')
        ->and(ClientVersion::resolve(ClientVersionMode::Latest, null, '26.3')->isLatest())->toBeTrue()
        ->and(ClientVersion::resolve(ClientVersionMode::Specific, ' 1.21.4 ', '26.3')->specific())->toBe('1.21.4')
        ->and(ClientVersion::resolve(ClientVersionMode::Specific, '', '26.3')->isLatest())->toBeTrue()
        ->and(ClientVersion::ofGame('')->isLatest())->toBeTrue();
});

it('flags a Minecraft mismatch by the number in the reported version, never for CS2 or latest', function (): void {
    $specific = ClientVersion::ofGame('26.3');

    expect($specific->mismatches(ServerKind::MinecraftJava, 'Paper 26.3'))->toBeFalse()
        ->and($specific->mismatches(ServerKind::MinecraftJava, 'Paper 26.3.1'))->toBeFalse()
        ->and($specific->mismatches(ServerKind::MinecraftJava, 'Paper 26.2'))->toBeTrue()
        ->and($specific->mismatches(ServerKind::MinecraftJava, 'Paper 26.30'))->toBeTrue()
        ->and($specific->mismatches(ServerKind::MinecraftJava, null))->toBeFalse()
        ->and($specific->mismatches(ServerKind::MinecraftJava, 'Spigot'))->toBeFalse()
        ->and($specific->mismatches(ServerKind::Cs2, '1.40.0.1'))->toBeFalse()
        ->and(ClientVersion::latest()->mismatches(ServerKind::MinecraftJava, 'Paper 26.2'))->toBeFalse()
        ->and(ClientVersion::ofGame('snapshot')->mismatches(ServerKind::MinecraftJava, 'Paper 26.2'))->toBeFalse();
});

describe('saving', function (): void {
    beforeEach(function (): void {
        $this->brand = $this->withBrand();
        $this->brandId = (string) $this->brand->getKey();
    });

    it('stores a game\'s version, treats blank as latest and audits the old and new value', function (): void {
        $game = gameOpsDispatch(SaveGame::class, $this->brandId, GameInput::from(['name' => 'Minecraft', 'slug' => 'minecraft', 'engine' => 'cs2', 'clientVersion' => '26.3']));

        expect($game->client_version)->toBe('26.3');

        gameOpsDispatch(SaveGame::class, $this->brandId, GameInput::from(['name' => 'Minecraft', 'slug' => 'minecraft', 'engine' => 'cs2', 'clientVersion' => '  ']), $game);

        expect($game->refresh()->client_version)->toBeNull();

        $audit = DB::table('audit_log_entries')->where('action', 'game-ops.game-updated')->first();
        $context = json_decode((string) json_encode(json_decode((string) $audit->context)), true);

        expect($context['client_version_before'])->toBe('26.3')
            ->and($context['client_version'])->toBeNull();
    });

    it('rejects a version that is not a short plain label', function (string $bad): void {
        expect(fn () => GameInput::validateAndCreate(['name' => 'X', 'slug' => 'x', 'engine' => 'cs2', 'clientVersion' => $bad]))
            ->toThrow(ValidationException::class);
    })->with(['leading dot' => '.26', 'markup' => '<b>26</b>', 'too long' => str_repeat('1', 33), 'slash' => '1/2']);

    it('makes a new server follow its game, and keeps a minecraft server\'s game', function (): void {
        $game = Game::factory()->create(['client_version' => '26.3']);
        $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['kind' => 'minecraft_java', 'port' => 25565, 'tvPort' => null, 'serverPassword' => null, 'gameId' => (string) $game->getKey()]));

        expect($server->client_version_mode)->toBe(ClientVersionMode::Game)
            ->and($server->client_version)->toBeNull()
            ->and($server->game_id)->toBe((string) $game->getKey())
            ->and($server->clientVersion($game->client_version)->specific())->toBe('26.3');
    });

    it('stores a specific version only in specific mode, needs the text, and keeps the mode when left out', function (): void {
        $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['clientVersionMode' => 'specific', 'clientVersion' => ' 1.21.4 ']));

        expect($server->client_version_mode)->toBe(ClientVersionMode::Specific)->and($server->client_version)->toBe('1.21.4');

        // Left out: the mode and the text stay.
        gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['name' => 'Hall A2']), $server);
        expect($server->refresh()->client_version_mode)->toBe(ClientVersionMode::Specific)->and($server->client_version)->toBe('1.21.4');

        // Specific without text and without a stored one is refused.
        expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['name' => 'Hall B', 'clientVersionMode' => 'specific'])))
            ->toThrow(ValidationException::class);

        // Latest drops the text.
        gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['clientVersionMode' => 'latest', 'clientVersion' => '9.9']), $server);
        expect($server->refresh()->client_version_mode)->toBe(ClientVersionMode::Latest)->and($server->client_version)->toBeNull();

        $audit = DB::table('audit_log_entries')->where('action', 'game-ops.server-updated')->orderByDesc('occurred_at')->orderByDesc('id')->first();
        $context = json_decode((string) $audit->context, true);

        expect($context['client_version_mode'])->toBe('latest')
            ->and($context['client_version_mode_before'])->toBe('specific')
            ->and($context['client_version_before'])->toBe('1.21.4');
    });

    it('reads the effective and the reported version into the console row and flags a Minecraft mismatch', function (): void {
        $game = Game::factory()->create(['client_version' => '26.3']);
        $server = StaticServer::factory()->minecraft()->create(['game_id' => $game->getKey()]);
        $row = fn (?ServerStatusData $status): StaticServerRowData => StaticServerRowData::ofModel(
            app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))->query(StaticServersQuery::class, [$this->brandId])->whereKey($server->getKey())->firstOrFail(),
            [],
            $status,
        );
        $reports = fn (string $version): ServerStatusData => new ServerStatusData(true, 1, 10, null, $version, 'MOTD', 5, now()->toIso8601String());

        expect($row(null)->effectiveClientVersion)->toBe('26.3')
            ->and($row(null)->versionMismatch)->toBeFalse()
            ->and($row($reports('Paper 26.3'))->versionMismatch)->toBeFalse()
            ->and($row($reports('Paper 26.2'))->versionMismatch)->toBeTrue();

        $server->forceFill(['client_version_mode' => ClientVersionMode::Latest])->save();

        expect($row($reports('Paper 26.2'))->effectiveClientVersion)->toBeNull()
            ->and($row($reports('Paper 26.2'))->versionMismatch)->toBeFalse();
    });
});

describe('the player page', function (): void {
    beforeEach(function (): void {
        $this->brand = $this->withBrand();
        $this->brandId = (string) $this->brand->getKey();
        $this->activateModule('game-ops', $this->brand);
        $this->eventId = (string) Str::ulid();
        $this->slug = 'lan-'.strtolower(substr($this->eventId, -6));

        event(new EventCreated(
            eventId: $this->eventId, brandId: $this->brandId, slug: $this->slug, name: 'SXLan 2026',
            startsAt: '2026-11-20 10:00:00', endsAt: '2026-11-22 18:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
        ));
        event(new EventPublished(eventId: $this->eventId, brandId: $this->brandId, publishedAt: now()->toIso8601String()));

        $assign = fn (StaticServer $server): StaticServer => tap($server, fn () => DB::table('game_ops_static_server_events')->insert([
            'id' => (string) Str::ulid(), 'brand_id' => $this->brandId, 'static_server_id' => $server->getKey(),
            'event_id' => $this->eventId, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->assign = $assign;

        $this->holder = User::factory()->create();
        Admission::factory()->forRegistration((string) Str::ulid())->assigned((string) $this->holder->getKey())->create([
            'brand_id' => $this->brandId, 'event_id' => $this->eventId, 'buyer_user_id' => $this->holder->getKey(), 'role' => 'attendee',
        ]);
    });

    it('shows a version chip only for a specific effective version', function (): void {
        $game = Game::factory()->create(['client_version' => '26.3']);
        ($this->assign)(StaticServer::factory()->minecraft()->visible()->create(['name' => 'A like the game', 'game_id' => $game->getKey()]));
        ($this->assign)(StaticServer::factory()->minecraft()->visible()->create(['name' => 'B latest', 'game_id' => $game->getKey(), 'client_version_mode' => ClientVersionMode::Latest]));
        ($this->assign)(StaticServer::factory()->minecraft()->visible()->create(['name' => 'C own', 'client_version_mode' => ClientVersionMode::Specific, 'client_version' => '1.21.4']));
        ($this->assign)(StaticServer::factory()->minecraft()->visible()->create(['name' => 'D nothing set']));

        $this->actingAs($this->holder)->get("/events/{$this->slug}/servers")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.servers.0.name', 'A like the game')->where('page.servers.0.clientVersion', '26.3')
            ->where('page.servers.1.name', 'B latest')->where('page.servers.1.clientVersion', null)
            ->where('page.servers.2.name', 'C own')->where('page.servers.2.clientVersion', '1.21.4')
            ->where('page.servers.3.name', 'D nothing set')->where('page.servers.3.clientVersion', null));
    });

    it('uses the game\'s setting for a match server and tells a visitor nothing', function (): void {
        $game = Game::factory()->create(['client_version' => '2.0']);
        $session = gameOpsNamedSession($game, 'Rocket', 'Aqua');
        $session->forceFill(['event_id' => $this->eventId])->save();
        Deployment::factory()->ready()->create(['match_session_id' => $session->getKey(), 'host' => 'match.sxlan.de', 'port' => 27016, 'tv_port' => 27021, 'state' => DeploymentState::InUse]);

        $this->actingAs($this->holder)->get("/events/{$this->slug}/servers")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.matchServers.0.clientVersion', '2.0'));

        $this->app->forgetScopedInstances();
        auth()->logout();
        $response = $this->get("/events/{$this->slug}/servers")->assertOk();

        expect($response->getContent())->not->toContain('2.0');
    });
});

describe('the API', function (): void {
    it('reads and writes the version on games and servers', function (): void {
        [$operator, , $secret] = apiTokenFor(['game-ops.manage-catalogue', 'game-ops.manage-servers']);
        $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
        app(BrandContext::class)->set($brand);
        $this->activateModule('game-ops', $brand);
        $headers = apiHeaders($secret);

        $game = $this->postJson(apiUrl('brands/sxlan/games'), ['name' => 'Minecraft', 'slug' => 'minecraft', 'engine' => 'cs2', 'clientVersion' => '26.3'], $headers)
            ->assertCreated()->assertJsonPath('data.clientVersion', '26.3')->json('data.id');

        $this->getJson(apiUrl('brands/sxlan/games'), $headers)->assertOk()->assertJsonPath('data.0.clientVersion', '26.3');
        $this->postJson(apiUrl('brands/sxlan/games'), ['name' => 'Bad', 'slug' => 'bad', 'engine' => 'cs2', 'clientVersion' => '../x'], $headers)->assertUnprocessable();

        $server = $this->postJson(apiUrl('brands/sxlan/servers'), ['name' => 'MC', 'kind' => 'minecraft_java', 'host' => 'mc.sxlan.de', 'port' => 25565, 'gameId' => $game], $headers)
            ->assertCreated()
            ->assertJsonPath('data.clientVersionMode', 'game')
            ->assertJsonPath('data.effectiveClientVersion', '26.3')
            ->json('data.id');

        $this->putJson(apiUrl("brands/sxlan/servers/{$server}"), ['name' => 'MC', 'host' => 'mc.sxlan.de', 'port' => 25565, 'clientVersionMode' => 'specific', 'clientVersion' => '1.21.4'], $headers)
            ->assertOk()
            ->assertJsonPath('data.clientVersionMode', 'specific')
            ->assertJsonPath('data.clientVersion', '1.21.4')
            ->assertJsonPath('data.effectiveClientVersion', '1.21.4')
            ->assertJsonPath('data.versionMismatch', false);

        $this->putJson(apiUrl("brands/sxlan/servers/{$server}"), ['name' => 'MC', 'host' => 'mc.sxlan.de', 'port' => 25565, 'clientVersionMode' => 'specific', 'clientVersion' => '<x>'], $headers)->assertUnprocessable();
        $this->putJson(apiUrl("brands/sxlan/servers/{$server}"), ['name' => 'MC', 'host' => 'mc.sxlan.de', 'port' => 25565, 'clientVersionMode' => 'latest'], $headers)
            ->assertOk()->assertJsonPath('data.effectiveClientVersion', null);
    });
});
