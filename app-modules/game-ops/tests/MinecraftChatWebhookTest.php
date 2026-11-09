<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\GameOps\Chat\MinecraftChatToken;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\GameOps\Http\GameOpsWebhookThrottle;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The Minecraft chat plugin's webhook (#760, D-GOP-21, contract
 * `mc-chat-contract.md`): bearer token per server, 202 with the count of new
 * lines, and every refusal the contract names.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    [$this->token, $hash] = MinecraftChatToken::issue();
    $this->server = StaticServer::factory()->minecraft()->create(['chat_token_hash' => $hash]);
});

/** @param array<string, mixed> $overrides */
function gameOpsMcLine(array $overrides = []): array
{
    return [
        'id' => bin2hex(random_bytes(16)),
        'at' => '2026-11-20T18:01:02.123Z',
        'player' => 'Steve',
        'text' => 'gg',
        ...$overrides,
    ];
}

/** @param list<array<string, mixed>> $lines */
function gameOpsMcPost(object $test, StaticServer|string $server, array $lines, ?string $token = 'use-test-token', array $headers = []): TestResponse
{
    $id = $server instanceof StaticServer ? $server->getKey() : $server;
    $token = $token === 'use-test-token' ? $test->token : $token;

    return $test->postJson(
        route('api.game-ops.webhooks.minecraft', ['server' => $id], absolute: false),
        ['lines' => $lines],
        ($token === null ? [] : ['Authorization' => 'Bearer '.$token]) + $headers,
    );
}

it('lives under the GameOps webhooks', function (): void {
    expect(route('api.game-ops.webhooks.minecraft', ['server' => $this->server->getKey()], absolute: false))
        ->toBe('/api/game-ops/webhooks/minecraft/'.$this->server->getKey());
});

it('takes a batch, keeps the lines with the text encrypted and no account, and stamps the last line time', function (): void {
    $this->freezeTime();

    gameOpsMcPost($this, $this->server, [gameOpsMcLine(['text' => 'gg wp']), gameOpsMcLine(['player' => 'Alex', 'text' => 'hello'])])
        ->assertStatus(202)
        ->assertExactJson(['accepted' => 2]);

    $lines = MinecraftChatLine::withoutBrandScope()->orderBy('player_name')->get();

    expect($lines)->toHaveCount(2)
        ->and($lines[0]->player_name)->toBe('Alex')
        ->and($lines[0]->text)->toBe('hello')
        ->and($lines[0]->direction)->toBe('in')
        ->and($lines[0]->static_server_id)->toBe($this->server->getKey())
        ->and(array_keys($lines[0]->getAttributes()))->not->toContain('user_id')
        ->and($this->server->refresh()->chat_last_line_at?->diffInSeconds(now(), true))->toBeLessThan(2);

    // At rest the text is ciphertext.
    $raw = DB::table('game_ops_minecraft_chat_lines')->where('player_name', 'Alex')->value('text');
    expect($raw)->not->toContain('hello');
});

it('is idempotent on the line id, also inside one batch, and answers 202 with 0 for a redelivered batch', function (): void {
    $a = gameOpsMcLine();
    $b = gameOpsMcLine();

    gameOpsMcPost($this, $this->server, [$a, $b, $a])->assertStatus(202)->assertExactJson(['accepted' => 2]);
    gameOpsMcPost($this, $this->server, [$a, $b])->assertStatus(202)->assertExactJson(['accepted' => 0]);

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(2)
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="in",outcome="duplicate"} 3');
});

it('keeps a line id per server: the same id on another server is a new line', function (): void {
    $other = StaticServer::factory()->minecraft()->create(['chat_token_hash' => MinecraftChatToken::hash($this->token)]);
    $line = gameOpsMcLine();

    gameOpsMcPost($this, $this->server, [$line])->assertExactJson(['accepted' => 1]);
    gameOpsMcPost($this, $other, [$line])->assertExactJson(['accepted' => 1]);
});

it('refuses a missing or wrong token with 401 and stores nothing', function (): void {
    Log::spy();

    gameOpsMcPost($this, $this->server, [gameOpsMcLine()], null)->assertUnauthorized();
    gameOpsMcPost($this, $this->server, [gameOpsMcLine()], 'kvxmc_wrong')->assertUnauthorized();
    // Another server's token is not this server's.
    gameOpsMcPost($this, $this->server, [gameOpsMcLine()], MinecraftChatToken::issue()[0])->assertUnauthorized();

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->atLeast()->once();
});

it('refuses a server that never generated a token with 401', function (): void {
    $fresh = StaticServer::factory()->minecraft()->create();

    gameOpsMcPost($this, $fresh, [gameOpsMcLine()])->assertUnauthorized();
});

it('answers 404 for an unknown, a CS2, a disabled server and a brand with GameOps off', function (): void {
    gameOpsMcPost($this, (string) Str::ulid(), [gameOpsMcLine()])->assertNotFound();

    $cs2 = StaticServer::factory()->create(['chat_token_hash' => MinecraftChatToken::hash($this->token)]);
    gameOpsMcPost($this, $cs2, [gameOpsMcLine()])->assertNotFound();

    $this->server->forceFill(['is_enabled' => false])->save();
    gameOpsMcPost($this, $this->server, [gameOpsMcLine()])->assertNotFound();

    $this->server->forceFill(['is_enabled' => true])->save();
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));
    gameOpsMcPost($this, $this->server, [gameOpsMcLine()])->assertNotFound();

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(0);
});

it('does not reveal a disabled server to somebody without its token', function (): void {
    $this->server->forceFill(['is_enabled' => false])->save();

    gameOpsMcPost($this, $this->server, [gameOpsMcLine()], 'kvxmc_wrong')->assertUnauthorized();
});

it('refuses more than 50 lines and more than 16 KB with 413', function (): void {
    $lines = array_map(fn (): array => gameOpsMcLine(), range(1, 51));
    gameOpsMcPost($this, $this->server, $lines)->assertStatus(413);

    gameOpsMcPost($this, $this->server, [gameOpsMcLine(['text' => str_repeat('a', 256)]), ...array_map(fn (): array => gameOpsMcLine(['text' => str_repeat('b', 256)]), range(1, 49))])
        ->assertStatus(413);

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(0);

    // Fifty short lines are fine.
    gameOpsMcPost($this, $this->server, array_map(fn (): array => gameOpsMcLine(), range(1, 50)))->assertStatus(202)->assertExactJson(['accepted' => 50]);
});

it('refuses a malformed body with 422', function (array $body): void {
    $this->postJson(
        route('api.game-ops.webhooks.minecraft', ['server' => $this->server->getKey()], absolute: false),
        $body,
        ['Authorization' => 'Bearer '.$this->token],
    )->assertStatus(422);

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(0);
})->with([
    'no lines key' => [[]],
    'lines not a list' => [['lines' => 'gg']],
    'a line that is not an object' => [['lines' => ['gg']]],
    'id not 32 hex' => [['lines' => [['id' => 'abc', 'at' => '2026-11-20T18:01:02Z', 'player' => 'Steve', 'text' => 'gg']]]],
    'no instant' => [['lines' => [['id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'at' => 'yesterday', 'player' => 'Steve', 'text' => 'gg']]]],
    'empty player' => [['lines' => [['id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'at' => '2026-11-20T18:01:02Z', 'player' => '', 'text' => 'gg']]]],
    'player too long' => [['lines' => [['id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'at' => '2026-11-20T18:01:02Z', 'player' => str_repeat('p', 33), 'text' => 'gg']]]],
    'text too long' => [['lines' => [['id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'at' => '2026-11-20T18:01:02Z', 'player' => 'Steve', 'text' => str_repeat('t', 257)]]]],
    'text not a string' => [['lines' => [['id' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'at' => '2026-11-20T18:01:02Z', 'player' => 'Steve', 'text' => 5]]]],
]);

it('refuses a body that is not JSON with 422', function (): void {
    $this->call('POST', route('api.game-ops.webhooks.minecraft', ['server' => $this->server->getKey()], absolute: false), [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
        'CONTENT_TYPE' => 'application/json',
    ], '{not json')->assertStatus(422);
});

it('drops empty and command lines and strips what a command line could read', function (): void {
    gameOpsMcPost($this, $this->server, [
        gameOpsMcLine(['text' => '   ']),
        gameOpsMcLine(['text' => '!home']),
        gameOpsMcLine(['text' => '.ready']),
        gameOpsMcLine(['text' => 'say "; stop']),
        gameOpsMcLine(['player' => 'x";y', 'text' => 'ok']),
    ])->assertStatus(202)->assertExactJson(['accepted' => 2]);

    $texts = MinecraftChatLine::withoutBrandScope()->orderBy('created_at')->get()->map(fn ($l) => [$l->player_name, $l->text])->all();

    expect($texts)->toBe([['Steve', 'say stop'], ['xy', 'ok']])
        ->and(gameOpsMetricsRendered())->toContain('outcome="dropped_empty"')
        ->and(gameOpsMetricsRendered())->toContain('outcome="dropped_command"');
});

it('announces a line for the competition room only while the server is assigned to one', function (): void {
    Event::fake([MinecraftChatReceived::class]);

    gameOpsMcPost($this, $this->server, [gameOpsMcLine()])->assertStatus(202);
    Event::assertNotDispatched(MinecraftChatReceived::class);

    $competition = (string) Str::ulid();
    $this->server->forceFill(['competition_id' => $competition])->save();
    $line = gameOpsMcLine(['text' => 'gg wp']);

    gameOpsMcPost($this, $this->server, [$line])->assertStatus(202);

    Event::assertDispatched(MinecraftChatReceived::class, fn (MinecraftChatReceived $e): bool => $e->competitionId === $competition
        && $e->serverId === $this->server->getKey()
        && $e->lineId === $line['id']
        && $e->playerName === 'Steve'
        && $e->message === 'gg wp'
        && $e->brandId === $this->brand->getKey());

    // A redelivery announces nothing again.
    gameOpsMcPost($this, $this->server, [$line])->assertStatus(202);
    Event::assertDispatchedTimes(MinecraftChatReceived::class, 1);
});

it('throttles per server and counts the outcomes', function (): void {
    for ($i = 0; $i < GameOpsWebhookThrottle::PER_MINUTE; $i++) {
        gameOpsMcPost($this, $this->server, [])->assertStatus(202);
    }

    gameOpsMcPost($this, $this->server, [gameOpsMcLine()])->assertStatus(429)->assertHeader('Retry-After');

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(0)
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_webhooks_total{source="minecraft",outcome="throttled"} 1')
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_webhooks_total{source="minecraft",outcome="accepted"} '.GameOpsWebhookThrottle::PER_MINUTE);
});

it('counts refusals by outcome', function (): void {
    gameOpsMcPost($this, $this->server, [gameOpsMcLine()], 'kvxmc_wrong');
    gameOpsMcPost($this, $this->server, [['id' => 'x']]);

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_webhooks_total{source="minecraft",outcome="rejected"} 1')
        ->toContain('konventix_game_ops_webhooks_total{source="minecraft",outcome="invalid"} 1');
});

it('never writes a line, a name or the token into the log', function (): void {
    Log::spy();

    gameOpsMcPost($this, $this->server, [gameOpsMcLine(['text' => 'secret words', 'player' => 'Notch'])], 'kvxmc_wrong');

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ! str_contains(json_encode([$message, $context]), 'secret words')
        && ! str_contains(json_encode([$message, $context]), 'Notch')
        && ! str_contains(json_encode([$message, $context]), 'kvxmc_wrong'))->once();
});
