<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Community\Events\CompetitionRoomMessagePosted;
use Konventix\GameOps\Actions\PruneMinecraftChatLines;
use Konventix\GameOps\Actions\ReplyInMinecraftChat;
use Konventix\GameOps\Jobs\RelayMinecraftChatLine;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\Rcon\RconClient;
use Konventix\GameOps\Servers\Rcon\RconFailed;
use Konventix\GameOps\Servers\Rcon\SourceRconClient;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * Konventix back into the game (#760, D-GOP-21/22): a competition-room web
 * line, or the desk's reply, is said in the Minecraft servers over RCON as
 * `tellraw @a`, through an encrypted unique job (retry once, then count and
 * drop). The RCON wire itself is tested against a real socket in a child
 * process; the rest swaps the client.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    $this->competition = (string) Str::ulid();
    $this->server = StaticServer::factory()->minecraft()->create(['competition_id' => $this->competition]);
    $this->rcon = gameOpsFakeRcon();
});

/** @param array<string, mixed> $overrides */
function gameOpsMcRoomEvent(string $competition, string $brandId, array $overrides = []): CompetitionRoomMessagePosted
{
    return new CompetitionRoomMessagePosted(...[
        'competitionId' => $competition,
        'brandId' => $brandId,
        'roomId' => (string) Str::ulid(),
        'messageId' => (string) Str::ulid(),
        'authorHandle' => 'alpha1',
        'isStaff' => false,
        'body' => 'gg',
        ...$overrides,
    ]);
}

it('says a competition-room line in every enabled Minecraft server of that competition, as tellraw', function (): void {
    $second = StaticServer::factory()->minecraft()->create(['competition_id' => $this->competition, 'host' => '10.99.1.9']);
    StaticServer::factory()->minecraft()->create(['competition_id' => (string) Str::ulid()]);
    StaticServer::factory()->minecraft()->disabled()->create(['competition_id' => $this->competition]);
    StaticServer::factory()->create(['competition_id' => $this->competition]);

    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey()));

    $hosts = array_column($this->rcon->calls, 'host');
    sort($hosts);

    expect($this->rcon->calls)->toHaveCount(2)
        ->and($hosts)->toBe(['10.99.1.5', '10.99.1.9'])
        ->and($this->rcon->calls[0]['command'])->toBe('tellraw @a {"text":"[Konventix] alpha1: gg"}')
        ->and($this->rcon->calls[0]['port'])->toBe(25575)
        ->and($this->rcon->calls[0]['password'])->toBe('mc-rcon-secret')
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="relayed"} 2');
});

it('marks the desk and keeps a quote or a backslash a quote or a backslash', function (): void {
    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey(), ['isStaff' => true, 'authorHandle' => 'desk1', 'body' => 'start "now"; \\stop']));

    expect($this->rcon->calls[0]['command'])->toBe('tellraw @a {"text":"[Konventix] [Orga] desk1: start now stop"}');
});

it('says nothing for a room whose competition has no Minecraft server, and drops a line with nothing safe in it', function (): void {
    event(gameOpsMcRoomEvent((string) Str::ulid(), $this->brand->getKey()));
    expect($this->rcon->calls)->toBe([]);

    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey(), ['body' => '😀;"']));
    expect($this->rcon->calls)->toBe([])
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="dropped_empty"} 1');
});

it('says nothing while GameOps is off for the brand', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey()));

    expect($this->rcon->calls)->toBe([]);
});

it('throttles per server: one line in two seconds, the web line stays', function (): void {
    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey()));
    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey(), ['body' => 'again']));

    expect($this->rcon->calls)->toHaveCount(1)
        ->and(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="throttled"} 1');

    $this->travel(3)->seconds();
    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey(), ['body' => 'later']));

    expect($this->rcon->calls)->toHaveCount(2);
});

it('queues an encrypted, unique job that carries the line and nothing of the room', function (): void {
    Queue::fake();

    event(gameOpsMcRoomEvent($this->competition, $this->brand->getKey(), ['messageId' => '01JMSG']));

    Queue::assertPushed(RelayMinecraftChatLine::class, fn (RelayMinecraftChatLine $job): bool => $job->serverId === $this->server->getKey()
        && $job->line === '[Konventix] alpha1: gg'
        && $job->uniqueId() === $this->server->getKey().':01JMSG'
        && $job instanceof ShouldBeEncrypted
        && $job instanceof ShouldBeUniqueUntilProcessing
        && $job->queue === 'game-ops');
});

it('retries a failed call once, then drops and counts the line', function (): void {
    $this->rcon->fail = true;
    $job = new RelayMinecraftChatLine($this->server->getKey(), 'k1', '[Konventix] a: b');
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(1, 2);
    $queueJob->shouldReceive('release')->once()->with(3);
    $job->setJob($queueJob);

    $job->handle(app(ActionDispatcher::class));

    $job->handle(app(ActionDispatcher::class));

    expect(gameOpsMetricsRendered())->toContain('konventix_game_ops_chat_lines_total{direction="out",outcome="failed"} 1');
});

it('skips a line for a server disabled or gated since it was queued', function (): void {
    $job = new RelayMinecraftChatLine($this->server->getKey(), 'k1', '[Konventix] a: b');
    $this->server->forceFill(['is_enabled' => false])->save();

    $job->handle(app(ActionDispatcher::class));
    expect($this->rcon->calls)->toBe([]);

    $this->server->forceFill(['is_enabled' => true])->save();
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));
    $job->handle(app(ActionDispatcher::class));

    expect($this->rcon->calls)->toBe([]);
});

it('counts a server without RCON password as a lost line, not a failed job', function (): void {
    $this->server->forceFill(['secrets' => null])->save();
    $job = new RelayMinecraftChatLine($this->server->getKey(), 'k1', '[Konventix] a: b');

    $job->handle(app(ActionDispatcher::class));

    expect($this->rcon->calls)->toBe([])
        ->and(gameOpsMetricsRendered())->toContain('outcome="failed"');
});

it('reports an exception by class only, never its message', function (): void {
    $this->server->forceFill(['host' => 'h'])->save();
    app()->instance(RconClient::class, new class implements RconClient
    {
        public function run(string $host, int $port, string $password, string $command): string
        {
            throw new LogicException('quotes the line: '.$command);
        }
    });
    $reported = [];
    $this->mock(ExceptionHandler::class, function ($mock) use (&$reported): void {
        $mock->shouldReceive('report')->andReturnUsing(function (Throwable $e) use (&$reported): void {
            $reported[] = $e->getMessage();
        });
    });

    (new RelayMinecraftChatLine($this->server->getKey(), 'k1', '[Konventix] secret words'))->handle(app(ActionDispatcher::class));

    expect($reported)->each->not->toContain('secret words');
});

it('says the desk reply in that one server only, keeps it as an out line and never names the operator', function (): void {
    StaticServer::factory()->minecraft()->create(['competition_id' => $this->competition, 'host' => '10.99.1.9']);

    $line = gameOpsDispatch(ReplyInMinecraftChat::class, $this->server, 'Start in 5 minutes');

    expect($this->rcon->calls)->toHaveCount(1)
        ->and($this->rcon->calls[0]['host'])->toBe('10.99.1.5')
        ->and($this->rcon->calls[0]['command'])->toBe('tellraw @a {"text":"[Konventix] [Orga]: Start in 5 minutes"}')
        ->and($line->direction)->toBe('out')
        ->and($line->player_name)->toBe('Orga')
        ->and($line->text)->toBe('Start in 5 minutes');
});

it('refuses a reply it cannot say', function (): void {
    expect(fn () => gameOpsDispatch(ReplyInMinecraftChat::class, $this->server, ';"'))->toThrow(ValidationException::class);

    $this->server->forceFill(['secrets' => null])->save();
    expect(fn () => gameOpsDispatch(ReplyInMinecraftChat::class, $this->server->refresh(), 'hi'))->toThrow(ValidationException::class);

    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(0);
});

it('refuses a second reply inside the budget', function (): void {
    gameOpsDispatch(ReplyInMinecraftChat::class, $this->server, 'one');

    expect(fn () => gameOpsDispatch(ReplyInMinecraftChat::class, $this->server, 'two'))->toThrow(ValidationException::class);
    expect(MinecraftChatLine::withoutBrandScope()->count())->toBe(1);
});

it('prunes lines past the retention and keeps the newer ones', function (): void {
    foreach ([40, 31, 29, 1] as $days) {
        (new MinecraftChatLine)->forceFill([
            'brand_id' => $this->brand->getKey(),
            'static_server_id' => $this->server->getKey(),
            'direction' => 'in',
            'said_at' => now()->subDays($days),
            'player_name' => "p{$days}",
            'text' => 'x',
        ])->save();
    }

    $deleted = app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(PruneMinecraftChatLines::class);

    expect($deleted)->toBe(2)
        ->and(MinecraftChatLine::withoutBrandScope()->orderBy('player_name')->pluck('player_name')->all())->toBe(['p1', 'p29']);

    $this->artisan('game-ops:prune-minecraft-chat')->assertSuccessful();
});

it('speaks Source RCON on a real socket: authenticates, runs the command, refuses a wrong password', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'rcon');
    $spawn = function (string $password) use ($file) {
        $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/rcon-server.php', $password, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $port = (int) trim((string) fgets($pipes[1]));

        return [$process, $pipes, $port];
    };

    [$process, $pipes, $port] = $spawn('hunter2');
    $answer = (new SourceRconClient(3.0))->run('127.0.0.1', $port, 'hunter2', 'tellraw @a {"text":"hi"}');
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    expect($answer)->toBe('')
        ->and(trim((string) file_get_contents($file)))->toBe('tellraw @a {"text":"hi"}');

    [$process, $pipes, $port] = $spawn('hunter2');
    expect(fn () => (new SourceRconClient(3.0))->run('127.0.0.1', $port, 'wrong', 'list'))->toThrow(RconFailed::class, 'RCON password refused.');
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_terminate($process);
    proc_close($process);

    expect(file_get_contents($file))->not->toContain('list');
    unlink($file);
});

it('fails fast with RconFailed when nothing listens', function (): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    expect(fn () => (new SourceRconClient(1.0))->run('127.0.0.1', $port, 'x', 'list'))->toThrow(RconFailed::class, 'RCON connection failed.');
});
