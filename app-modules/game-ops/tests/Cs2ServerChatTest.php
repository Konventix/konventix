<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\GameOps\Actions\AssertCs2LogAddress;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\RemoveCs2LogAddress;
use Konventix\GameOps\Actions\RotateServerChatToken;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Chat\Cs2ChatLog;
use Konventix\GameOps\Chat\Cs2LogSecret;
use Konventix\GameOps\Database\Factories\StaticServerFactory;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Jobs\SyncCs2LogAddress;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\ServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\StaticServerOptionsQuery;
use Konventix\GameOps\Servers\Rcon\RconClient;
use Konventix\GameOps\Servers\Rcon\RconFailed;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * CS2 catalogue servers on the console chat page (#760, D-GOP-27): the log
 * parser against real CS2 lines, the fun server's webhook and its refusals,
 * the tournament desk never getting a fun server, Konventix's own HTTP log
 * address on the server (added when missing, never doubled, only its own
 * removed), the chat of matches played on a server, and replies as `say`.
 */
beforeEach(function (): void {
    config(['game-ops.status.allow_private' => true]);
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
});

/** A fake RCON server that answers `logaddress_list_http` with what it "has". */
function gameOpsCs2Rcon(string $listed = ''): object
{
    $fake = new class implements RconClient
    {
        /** @var list<array{host: string, port: int, password: string, command: string}> */
        public array $calls = [];

        public string $listed = '';

        public bool $fail = false;

        public function run(string $host, int $port, string $password, string $command): string
        {
            if ($this->fail) {
                throw new RconFailed('down');
            }

            $this->calls[] = compact('host', 'port', 'password', 'command');

            return $command === 'logaddress_list_http' ? $this->listed : '';
        }

        /** @return list<string> */
        public function commands(): array
        {
            return array_column($this->calls, 'command');
        }
    };
    $fake->listed = $listed;
    app()->instance(RconClient::class, $fake);

    return $fake;
}

function gameOpsFunUrl(StaticServer $server): string
{
    return Cs2LogSecret::url((string) $server->getKey(), StaticServerFactory::FUN_SECRET);
}

function gameOpsCs2Post(object $test, StaticServer|string $server, string $body, string $secret = StaticServerFactory::FUN_SECRET): TestResponse
{
    $id = $server instanceof StaticServer ? $server->getKey() : $server;

    return $test->call('POST', "/api/game-ops/webhooks/cs2-log/{$id}/{$secret}", [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body);
}

const GAME_OPS_CS2_LOG = <<<'LOG'
L 11/09/2026 - 10:00:00: "Name<2><[U:1:12345]><CT>" say "gg wp"
L 11/09/2026 - 10:00:01: "Other<3><[U:1:67890]><TERRORIST>" say_team "rush b"
L 11/09/2026 - 10:00:02: Server cvar "mp_maxrounds" "24"
L 11/09/2026 - 10:00:03: "Name<2><[U:1:12345]><CT>" killed "Other<3><[U:1:67890]><TERRORIST>" with "ak47"
L 11/09/2026 - 10:00:04: "Console<0><Console><Console>" say "[Konventix] Orga: hello"
L 11/09/2026 - 10:00:05: "Bot<4><BOT><CT>" say "beep"
LOG;

it('reads only the chat of real players out of a log, and never returns a SteamID', function (): void {
    $lines = Cs2ChatLog::parse(GAME_OPS_CS2_LOG);

    expect($lines)->toHaveCount(2)
        ->and([$lines[0]['player'], $lines[0]['text'], $lines[0]['team']])->toBe(['Name', 'gg wp', false])
        ->and([$lines[1]['player'], $lines[1]['text'], $lines[1]['team']])->toBe(['Other', 'rush b', true])
        ->and(json_encode($lines))->not->toContain('12345')->not->toContain('67890')->not->toContain('U:1');
});

it('keeps a name with quotes and angle brackets whole and cannot be forged by a text', function (): void {
    $log = implode("\n", [
        'L 11/09/2026 - 10:00:00: "Mr "Q" <b><x>" say "hi"',
        'L 11/09/2026.- 10:00:00: bogus',
        'L 11/09/2026 - 10:00:01.250: "Eve<5><[U:1:5]><CT>" say "<1><[U:1:9]><T>" say "forged"',
        "L 11/09/2026 - 10:00:02: \"Win<6><STEAM_1:0:123>\" say \"x\"\r",
    ]);

    $lines = Cs2ChatLog::parse($log);

    expect(array_column($lines, 'player'))->toBe(['Eve']);
    expect($lines[0]['text'])->toBe('<1><[U:1:9]><T>" say "forged');

    $named = Cs2ChatLog::parse('L 11/09/2026 - 10:00:00: "Mr "Q" <b><x><7><[U:1:1]><CT>" say "hi"');
    expect($named[0]['player'])->toBe('Mr "Q" <b><x>')->and($named[0]['text'])->toBe('hi');
});

it('gives the same line the same id and another instant another', function (): void {
    $a = Cs2ChatLog::parse('L 11/09/2026 - 10:00:00: "A<2><[U:1:1]><CT>" say "gg"');
    $b = Cs2ChatLog::parse('L 11/09/2026 - 10:00:00: "A<2><[U:1:1]><CT>" say "gg"');
    $c = Cs2ChatLog::parse('L 11/09/2026 - 10:00:01: "A<2><[U:1:1]><CT>" say "gg"');

    expect($a[0]['id'])->toBe($b[0]['id'])->not->toBe($c[0]['id'])->and($a[0]['id'])->toMatch('/^[0-9a-f]{32}$/');
});

describe('the fun server webhook', function (): void {
    beforeEach(function (): void {
        $this->server = StaticServer::factory()->fun()->create(['name' => 'Fun 1']);
    });

    it('lives under the GameOps webhooks', function (): void {
        expect(route('api.game-ops.webhooks.cs2-log', ['server' => $this->server->getKey(), 'secret' => 'kvxcs2_abcdefghijklmnopqrstu'], absolute: false))
            ->toBe('/api/game-ops/webhooks/cs2-log/'.$this->server->getKey().'/kvxcs2_abcdefghijklmnopqrstu');
    });

    it('stores the chat of a log, marks team chat, keeps no SteamID anywhere and stamps the last line', function (): void {
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertStatus(202)->assertExactJson(['accepted' => 2]);

        $lines = ServerChatLine::withoutBrandScope()->orderBy('player_name')->get();

        expect($lines)->toHaveCount(2)
            ->and($lines[0]->player_name)->toBe('Name')
            ->and($lines[0]->text)->toBe('gg wp')
            ->and($lines[0]->is_team)->toBeFalse()
            ->and($lines[0]->source)->toBe('server')
            ->and($lines[1]->is_team)->toBeTrue()
            ->and($this->server->refresh()->chat_last_line_at)->not->toBeNull();

        // The text is encrypted at rest; no table holds a SteamID. The probe has a space:
        // a ULID or the base64 of the ciphertext can contain "gg" by chance (pipeline 4570).
        $raw = DB::table('game_ops_minecraft_chat_lines')->get()->toJson().DB::table('game_ops_webhook_receipts')->get()->toJson();
        expect($raw)->not->toContain('gg wp')->not->toContain('12345')->not->toContain('U:1');
    });

    it('takes a redelivered log once', function (): void {
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertExactJson(['accepted' => 2]);
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertStatus(202)->assertExactJson(['accepted' => 0]);

        expect(ServerChatLine::withoutBrandScope()->count())->toBe(2);
    });

    it('answers 202 with nothing stored for a log without chat', function (): void {
        gameOpsCs2Post($this, $this->server, 'L 11/09/2026 - 10:00:02: Server cvar "mp_maxrounds" "24"')->assertStatus(202)->assertExactJson(['accepted' => 0]);

        expect(ServerChatLine::withoutBrandScope()->count())->toBe(0);
    });

    it('runs a line through the filter and the sanitiser like every other chat', function (): void {
        gameOpsCs2Post($this, $this->server, implode("\n", [
            'L 11/09/2026 - 10:00:00: "A<2><[U:1:1]><CT>" say ".ready"',
            'L 11/09/2026 - 10:00:00: "A<2><[U:1:1]><CT>" say "!rtv"',
            'L 11/09/2026 - 10:00:00: "A<2><[U:1:1]><CT>" say "a; quit"',
        ]))->assertExactJson(['accepted' => 1]);

        expect(ServerChatLine::withoutBrandScope()->sole()->text)->toBe('a quit');
    });

    it('refuses a wrong or empty secret with 401 and an unknown, non-fun, Minecraft or disabled server with 404', function (): void {
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG, 'kvxcs2_wrong-secret-0123456789ab')->assertStatus(401);

        $plain = StaticServer::factory()->create(['name' => 'Plain']);
        $plain->forceFill(['chat_token_hash' => hash('sha256', StaticServerFactory::FUN_SECRET)])->save();
        gameOpsCs2Post($this, $plain, GAME_OPS_CS2_LOG)->assertNotFound();

        $mc = StaticServer::factory()->minecraft()->create(['name' => 'Craft', 'chat_token_hash' => hash('sha256', StaticServerFactory::FUN_SECRET)]);
        gameOpsCs2Post($this, $mc, GAME_OPS_CS2_LOG)->assertNotFound();

        gameOpsCs2Post($this, (string) Str::ulid(), GAME_OPS_CS2_LOG)->assertNotFound();

        // A fun server without a stored hash cannot be reached at all.
        $this->server->forceFill(['chat_token_hash' => null])->save();
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertStatus(401);
        $this->server->forceFill(['chat_token_hash' => hash('sha256', StaticServerFactory::FUN_SECRET), 'is_enabled' => false])->save();
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertNotFound();
        // ...and a stranger with the wrong secret learns nothing of the disabled state.
        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG, 'kvxcs2_wrong-secret-0123456789ab')->assertStatus(401);

        expect(ServerChatLine::withoutBrandScope()->count())->toBe(0);
    });

    it('refuses a secret that is no secret by shape, and a body over 64 KB', function (): void {
        $this->call('POST', "/api/game-ops/webhooks/cs2-log/{$this->server->getKey()}/short")->assertNotFound();

        gameOpsCs2Post($this, $this->server, str_repeat('x', 65537))->assertStatus(413);
    });

    it('answers 404 while GameOps is off for the brand', function (): void {
        $this->app->forgetScopedInstances();
        Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertNotFound();
    });

    it('announces public lines to the competition room, never team chat', function (): void {
        Event::fake([MinecraftChatReceived::class]);
        $competition = (string) Str::ulid();
        $this->server->forceFill(['competition_id' => $competition])->save();

        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG)->assertExactJson(['accepted' => 2]);

        Event::assertDispatchedTimes(MinecraftChatReceived::class, 1);
        Event::assertDispatched(MinecraftChatReceived::class, fn (MinecraftChatReceived $event): bool => $event->competitionId === $competition && $event->message === 'gg wp');
    });

    it('keeps the webhook secret out of the log when it refuses', function (): void {
        Log::spy();

        gameOpsCs2Post($this, $this->server, GAME_OPS_CS2_LOG, 'kvxcs2_wrong-secret-0123456789ab')->assertStatus(401);

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ! str_contains(json_encode($context), 'wrong-secret'));
    });
});

describe('the tournament desk', function (): void {
    beforeEach(function (): void {
        Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class]);
        $this->game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    });

    it('never offers a fun server and refuses to attach it', function (): void {
        $fun = StaticServer::factory()->fun()->create(['name' => 'Fun 1']);
        $normal = StaticServer::factory()->create(['name' => 'Hall A']);

        $options = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))
            ->query(StaticServerOptionsQuery::class, (string) $this->brand->getKey(), (string) $this->game->getKey())->get();

        expect($options->pluck('name')->all())->toBe(['Hall A']);

        $session = gameOpsNamedSession($this->game);

        expect(fn () => gameOpsDispatch(AttachManualServer::class, $session, null, (string) $fun->getKey()))
            ->toThrow(ValidationException::class, 'This server is not available for this match.');

        expect($session->refresh()->currentDeployment())->toBeNull();
        expect(gameOpsDispatch(AttachManualServer::class, $session, null, (string) $normal->getKey())->static_server_id)->toBe((string) $normal->getKey());
    });
});

describe('the switch', function (): void {
    beforeEach(function (): void {
        Queue::fake([SyncCs2LogAddress::class]);
        $this->brandId = (string) $this->brand->getKey();
    });

    it('is off by default and changes nothing for a server saved without it', function (): void {
        $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

        expect($server->is_fun_server)->toBeFalse()
            ->and($server->chat_log_secret)->toBeNull()
            ->and($server->chat_token_hash)->toBeNull();
        Queue::assertNothingPushed();
    });

    it('gives a switched-on server a secret, keeps only its hash for the webhook and queues the registration', function (): void {
        $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['isFunServer' => true]));

        expect($server->is_fun_server)->toBeTrue()
            ->and($server->chat_log_secret)->toStartWith('kvxcs2_')
            ->and($server->chat_token_hash)->toBe(hash('sha256', $server->chat_log_secret))
            ->and(DB::table('game_ops_static_servers')->value('chat_log_secret'))->not->toContain('kvxcs2_');
        Queue::assertPushed(SyncCs2LogAddress::class, fn (SyncCs2LogAddress $job): bool => $job->serverId === (string) $server->getKey() && $job->removeUrl === null);

        // A save that leaves the switch out keeps it, and its secret.
        $again = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['rconPassword' => null, 'serverPassword' => null, 'notes' => 'x']), $server);
        expect($again->is_fun_server)->toBeTrue()->and($again->chat_log_secret)->toBe($server->chat_log_secret);
        Queue::assertPushed(SyncCs2LogAddress::class, 1);
    });

    it('drops the secret when it goes off and hands the registered address to the job to remove', function (): void {
        $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['isFunServer' => true]));
        $url = Cs2LogSecret::url((string) $server->getKey(), $server->chat_log_secret);

        $off = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['isFunServer' => false, 'rconPassword' => null, 'serverPassword' => null]), $server);

        expect($off->is_fun_server)->toBeFalse()->and($off->chat_log_secret)->toBeNull()->and($off->chat_token_hash)->toBeNull();
        Queue::assertPushed(SyncCs2LogAddress::class, fn (SyncCs2LogAddress $job): bool => $job->removeUrl === $url);
    });

    it('refuses a fun server without an RCON password, a Minecraft one and one a match holds', function (): void {
        expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['isFunServer' => true, 'rconPassword' => null])))
            ->toThrow(ValidationException::class);

        expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['isFunServer' => true, 'kind' => 'minecraft_java', 'port' => 25565, 'rconPort' => 25575])))
            ->toThrow(ValidationException::class, 'Only a CS2 server can be a fun server.');

        $held = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['name' => 'Held']));
        gameOpsBookStaticServer($held, gameOpsNamedSession(Game::factory()->create()));

        expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['name' => 'Held', 'isFunServer' => true, 'rconPassword' => null, 'serverPassword' => null]), $held))
            ->toThrow(ValidationException::class, 'A server that a match holds cannot become a fun server.');

        expect($held->refresh()->is_fun_server)->toBeFalse();
        Queue::assertNothingPushed();
    });

    it('replaces the secret on rotation and queues removing the old address', function (): void {
        $server = StaticServer::factory()->fun()->create();
        $old = gameOpsFunUrl($server);

        expect(gameOpsDispatch(RotateServerChatToken::class, $server))->toBeNull();

        $server->refresh();
        expect($server->chat_log_secret)->not->toBe(StaticServerFactory::FUN_SECRET)
            ->and($server->chat_token_hash)->toBe(hash('sha256', $server->chat_log_secret));
        Queue::assertPushed(SyncCs2LogAddress::class, fn (SyncCs2LogAddress $job): bool => $job->removeUrl === $old);

        expect(fn () => gameOpsDispatch(RotateServerChatToken::class, StaticServer::factory()->create(['name' => 'Plain'])))->toThrow(ValidationException::class);
    });
});

describe('the log address on the server', function (): void {
    beforeEach(function (): void {
        $this->server = StaticServer::factory()->fun()->create(['name' => 'Fun 1']);
    });

    it('adds it when the server does not list it, turning logging on, and records when it was seen', function (): void {
        $rcon = gameOpsCs2Rcon('http://tmt2.example/hook');

        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeTrue();

        expect($rcon->commands())->toBe(['logaddress_list_http', 'log on', 'logaddress_add_http "'.gameOpsFunUrl($this->server).'"'])
            ->and($rcon->calls[0]['host'])->toBe('10.99.1.5')
            ->and($rcon->calls[0]['port'])->toBe(27015)
            ->and($rcon->calls[0]['password'])->toBe('static-rcon-secret')
            ->and($this->server->refresh()->chat_log_registered_at)->not->toBeNull();
    });

    it('does not add it twice and never sends delall', function (): void {
        $rcon = gameOpsCs2Rcon("1. http://tmt2.example/hook\n2. ".gameOpsFunUrl($this->server));

        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeTrue()
            ->and(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeTrue();

        expect($rcon->commands())->toBe(['logaddress_list_http', 'logaddress_list_http']);
    });

    it('removes only its own address and nothing when it is not listed', function (): void {
        $rcon = gameOpsCs2Rcon("http://tmt2.example/hook\n".gameOpsFunUrl($this->server));

        expect(gameOpsDispatch(RemoveCs2LogAddress::class, $this->server, gameOpsFunUrl($this->server)))->toBeTrue();

        expect($rcon->commands())->toBe(['logaddress_list_http', 'logaddress_del_http "'.gameOpsFunUrl($this->server).'"']);

        $none = gameOpsCs2Rcon('http://tmt2.example/hook');
        expect(gameOpsDispatch(RemoveCs2LogAddress::class, $this->server, gameOpsFunUrl($this->server)))->toBeTrue()
            ->and($none->commands())->toBe(['logaddress_list_http'])
            ->and(implode(' ', $rcon->commands()))->not->toContain('delall');
    });

    it('leaves a server that is off, disabled or unreachable alone and keeps the last confirmation', function (): void {
        $rcon = gameOpsCs2Rcon();

        $this->server->forceFill(['is_enabled' => false])->save();
        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeFalse();
        $this->server->forceFill(['is_enabled' => true, 'is_fun_server' => false])->save();
        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeFalse()->and($rcon->calls)->toBe([]);

        $this->server->forceFill(['is_fun_server' => true])->save();
        $rcon->fail = true;
        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeFalse()
            ->and($this->server->refresh()->chat_log_registered_at)->toBeNull();
    });

    it('does not connect to an address the status probe would refuse', function (): void {
        config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '']);
        $rcon = gameOpsCs2Rcon();

        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeFalse()->and($rcon->calls)->toBe([]);

        config(['game-ops.status.allow_cidrs' => '10.99.1.0/24']);
        expect(gameOpsDispatch(AssertCs2LogAddress::class, $this->server))->toBeTrue()->and($rcon->calls)->not->toBe([]);
    });

    it('queues a check for every switched-on, enabled fun server of an active brand, every five minutes', function (): void {
        Queue::fake([SyncCs2LogAddress::class]);
        StaticServer::factory()->create(['name' => 'Plain']);
        StaticServer::factory()->fun()->disabled()->create(['name' => 'Fun off']);

        $this->artisan('game-ops:assert-cs2-log-addresses')->assertSuccessful();

        Queue::assertPushed(SyncCs2LogAddress::class, 1);
        Queue::assertPushed(SyncCs2LogAddress::class, fn (SyncCs2LogAddress $job): bool => $job->serverId === (string) $this->server->getKey());
    });

    it('runs the sync job: removes the old address, then asserts the current one', function (): void {
        $rcon = gameOpsCs2Rcon();
        $old = 'https://app.example/api/game-ops/webhooks/cs2-log/'.$this->server->getKey().'/kvxcs2_old-secret-0123456789abc';

        (new SyncCs2LogAddress((string) $this->server->getKey(), $old))->handle(app(ActionDispatcher::class));

        expect($rcon->commands())->toContain('logaddress_list_http')->toContain('log on')
            ->and($rcon->commands()[count($rcon->commands()) - 1])->toBe('logaddress_add_http "'.gameOpsFunUrl($this->server).'"');
    });
});

describe('the console chat page for a CS2 server', function (): void {
    beforeEach(function (): void {
        $this->server = StaticServer::factory()->create(['name' => 'Hall A']);
        [$this->operator, $this->admin] = gameOpsConsole($this->brand);
        $this->base = "http://{$this->operator->admin_host}/admin/game-ops/servers/{$this->server->getKey()}/chat";
    });

    it('opens for a CS2 server with no webhook URL and no secret in sight', function (): void {
        $this->server->forceFill(['is_fun_server' => true, 'chat_log_secret' => StaticServerFactory::FUN_SECRET, 'chat_token_hash' => hash('sha256', StaticServerFactory::FUN_SECRET)])->save();

        $response = $this->actingAs($this->admin)->get($this->base);

        $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/servers/Chat')
            ->where('server.kind', 'cs2')
            ->where('server.webhookUrl', null)
            ->where('server.isFunServer', true)
            ->where('server.canReply', true));
        expect($response->getContent())->not->toContain(StaticServerFactory::FUN_SECRET)->not->toContain(hash('sha256', StaticServerFactory::FUN_SECRET));
    });

    it('shows the chat of matches played on the server, and none from a match elsewhere', function (): void {
        $brandId = (string) $this->brand->getKey();
        $session = gameOpsNamedSession(Game::factory()->create());
        gameOpsBookStaticServer($this->server, $session);

        // A match on another catalogue server, and one with no catalogue server (Spawnpoint or a typed address).
        $other = StaticServer::factory()->create(['name' => 'Hall B']);
        $elsewhere = gameOpsNamedSession(Game::factory()->create());
        gameOpsBookStaticServer($other, $elsewhere);
        $spawnpoint = gameOpsNamedSession(Game::factory()->create());

        $said = fn (string $sessionId, string $name, string $text, string $at) => event(new GameChatReceived(matchId: (string) Str::ulid(), brandId: $brandId, sessionId: $sessionId, userId: null, playerName: $name, message: $text, saidAt: $at));

        $said((string) $session->getKey(), 'alpha1', 'glhf', '2026-11-21T18:30:00.000000+00:00');
        // TMT2 redelivers: the same line, once.
        $said((string) $session->getKey(), 'alpha1', 'glhf', '2026-11-21T18:30:00.000000+00:00');
        $said((string) $elsewhere->getKey(), 'b', 'hi', '2026-11-21T18:31:00.000000+00:00');
        $said((string) $spawnpoint->getKey(), 'c', 'yo', '2026-11-21T18:32:00.000000+00:00');

        $line = ServerChatLine::withoutBrandScope()->where('static_server_id', $this->server->getKey())->sole();
        expect($line->source)->toBe('match')
            ->and($line->player_name)->toBe('alpha1')
            ->and($line->text)->toBe('glhf')
            ->and($this->server->refresh()->chat_last_line_at)->toBeNull()
            ->and(ServerChatLine::withoutBrandScope()->count())->toBe(2);

        $this->actingAs($this->admin)->get($this->base)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lines.0.source', 'match')->where('lines.0.text', 'glhf')->where('lines.0.isTeam', false)->has('lines', 1));
    });

    it('says a desk reply in the game as say over RCON, also while a match runs on the server', function (): void {
        $rcon = gameOpsFakeRcon();
        gameOpsBookStaticServer($this->server, gameOpsNamedSession(Game::factory()->create()), DeploymentState::InUse);

        $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/reply", ['text' => 'Start in "5"; quit'])->assertRedirect($this->base);

        $kept = ServerChatLine::withoutBrandScope()->sole();
        expect($kept->direction)->toBe('out')->and($kept->text)->toBe('Start in 5 quit')
            ->and($rcon->calls)->toHaveCount(1)
            ->and($rcon->calls[0]['command'])->toBe('say [Konventix] [Orga]: Start in 5 quit')
            ->and($rcon->calls[0]['port'])->toBe(27015)
            ->and($rcon->calls[0]['host'])->toBe('10.99.1.5')
            ->and($rcon->calls[0]['password'])->toBe('static-rcon-secret');
    });

    it('refuses a reply when the server has no RCON password, is disabled or may not be reached', function (): void {
        $rcon = gameOpsFakeRcon();

        $this->server->forceFill(['secrets' => ['server_password' => 'x']])->save();
        $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/reply", ['text' => 'hi'])->assertSessionHasErrors('text');

        $this->server->forceFill(['secrets' => ['rcon_password' => 'r']])->save();
        config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '']);
        $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/reply", ['text' => 'hi'])->assertSessionHasErrors('text');

        expect($rcon->calls)->toBe([])->and(ServerChatLine::withoutBrandScope()->count())->toBe(0);
    });

    it('refuses to rotate a secret on a server that is no fun server and shows no token', function (): void {
        $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/token")->assertSessionHasErrors('server');

        expect($this->server->refresh()->chat_token_hash)->toBeNull();
    });

    it('answers 403 without manage-servers', function (): void {
        [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);

        $this->actingAs($viewer)->get($this->base)->assertForbidden();
        $this->actingAs($viewer)->post("{$this->base}/reply", ['text' => 'hi'])->assertForbidden();
    });
});

describe('the competition room', function (): void {
    it('says a room line in a fun server of the competition as say, and not in a plain CS2 server', function (): void {
        $rcon = gameOpsFakeRcon();
        $competition = (string) Str::ulid();
        $fun = StaticServer::factory()->fun()->create(['name' => 'Fun 1', 'competition_id' => $competition]);
        StaticServer::factory()->create(['name' => 'Plain', 'host' => '10.99.1.9', 'competition_id' => $competition]);

        event(new CompetitionRoomMessagePosted(
            competitionId: $competition,
            brandId: (string) $this->brand->getKey(),
            roomId: (string) Str::ulid(),
            messageId: (string) Str::ulid(),
            authorHandle: 'alpha1',
            isStaff: false,
            body: 'gg',
        ));

        expect($rcon->calls)->toHaveCount(1)
            ->and($rcon->calls[0]['command'])->toBe('say [Konventix] alpha1: gg')
            ->and($rcon->calls[0]['host'])->toBe($fun->host);
    });
});
