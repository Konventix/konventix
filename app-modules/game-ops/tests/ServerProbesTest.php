<?php

declare(strict_types=1);

use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Servers\ProbeTarget;
use Konventix\GameOps\Status\ProbeAddress;
use Konventix\GameOps\Status\ProbeResult;
use Konventix\GameOps\Status\ProbeRound;
use Konventix\GameOps\Status\Probes\Text;

/**
 * The two protocol clients against fake servers on 127.0.0.1 (no network in
 * CI): `Fixtures/fake-game-server.php` runs as a child process, so the probe
 * under test really talks sockets and really times out. Helper names are
 * prefixed: Pest helpers are process-global (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    config([
        'game-ops.status.allow_private' => true,
        'game-ops.status.probe_timeout' => 1.0,
        'game-ops.status.round_budget' => 3.0,
    ]);
});

afterEach(fn () => gameOpsStopFakeGameServers());

function gameOpsProbe(ServerKind $kind, int $port, string $host = '127.0.0.1'): ProbeResult
{
    $target = new ProbeTarget($kind, $host, $port, 'static', '01TESTSERVER0000000000000A');

    return (new ProbeRound)->run([$target])[ProbeRound::key($target)];
}

it('reads a CS2 server through A2S_INFO', function (): void {
    $result = gameOpsProbe(ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s'));

    expect($result->online)->toBeTrue()
        ->and($result->failure)->toBeNull()
        ->and($result->name)->toBe('Test Cup #1')
        ->and($result->map)->toBe('de_mirage')
        ->and($result->players)->toBe(7)
        ->and($result->maxPlayers)->toBe(10)
        ->and($result->version)->toBe('1.40.0.5')
        ->and($result->latencyMs)->toBeInt()->toBeLessThan(500);
});

it('answers the challenge a CS2 server sends and asks again', function (): void {
    $result = gameOpsProbe(ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s-challenge'));

    expect($result->online)->toBeTrue()
        ->and($result->players)->toBe(7);
});

it('gives up on a server that challenges forever', function (): void {
    $result = gameOpsProbe(ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s-challenge-loop'));

    expect($result->online)->toBeFalse()
        ->and($result->failure)->toBe(ProbeResult::FAILURE_INVALID);
});

it('calls garbage, split packets and truncated answers invalid on UDP', function (string $mode): void {
    $result = gameOpsProbe(ServerKind::Cs2, gameOpsFakeGameServer('udp', $mode));

    expect($result->online)->toBeFalse()
        ->and($result->failure)->toBe(ProbeResult::FAILURE_INVALID);
})->with(['garbage', 'split', 'truncated']);

it('times a silent UDP server out in about one timeout', function (): void {
    $port = gameOpsFakeGameServer('udp', 'silent');
    $started = microtime(true);
    $result = gameOpsProbe(ServerKind::Cs2, $port);

    expect($result->failure)->toBe(ProbeResult::FAILURE_TIMEOUT)
        ->and(microtime(true) - $started)->toBeLessThan(2.0);
});

it('calls a closed UDP port refused or silent, never online', function (): void {
    $result = gameOpsProbe(ServerKind::Cs2, gameOpsClosedPort('udp'));

    expect($result->online)->toBeFalse()
        ->and($result->failure)->toBeIn([ProbeResult::FAILURE_REFUSED, ProbeResult::FAILURE_TIMEOUT]);
});

it('reads a Minecraft server through Server List Ping, with ping and pong', function (): void {
    $result = gameOpsProbe(ServerKind::MinecraftJava, gameOpsFakeGameServer('tcp', 'slp'));

    expect($result->online)->toBeTrue()
        ->and($result->version)->toBe('Paper 1.21.4')
        ->and($result->name)->toBe('LAN Survival')
        ->and($result->players)->toBe(7)
        ->and($result->maxPlayers)->toBe(40)
        ->and($result->latencyMs)->toBeInt()->toBeLessThan(500);
});

it('never keeps a player name from the status sample', function (): void {
    $result = gameOpsProbe(ServerKind::MinecraftJava, gameOpsFakeGameServer('tcp', 'slp'));

    expect(json_encode($result))->not->toContain('SecretSteve')
        ->and(json_encode(get_object_vars($result)))->not->toContain('SecretSteve');
});

it('strips formatting codes from a plain-string MOTD', function (): void {
    $result = gameOpsProbe(ServerKind::MinecraftJava, gameOpsFakeGameServer('tcp', 'slp-legacy-motd'));

    expect($result->name)->toBe('Hello world');
});

it('keeps the status answer when the pong never comes', function (): void {
    $result = gameOpsProbe(ServerKind::MinecraftJava, gameOpsFakeGameServer('tcp', 'slp-nopong'));

    expect($result->online)->toBeTrue()
        ->and($result->players)->toBe(7)
        ->and($result->latencyMs)->toBeInt();
});

it('calls garbage, non-JSON and oversized answers invalid on TCP', function (string $mode): void {
    $result = gameOpsProbe(ServerKind::MinecraftJava, gameOpsFakeGameServer('tcp', $mode));

    expect($result->online)->toBeFalse()
        ->and($result->failure)->toBe(ProbeResult::FAILURE_INVALID);
})->with(['slp-garbage', 'slp-notjson', 'slp-huge']);

it('calls a refused TCP connection refused', function (): void {
    $result = gameOpsProbe(ServerKind::MinecraftJava, gameOpsClosedPort('tcp'));

    expect($result->online)->toBeFalse()
        ->and($result->failure)->toBe(ProbeResult::FAILURE_REFUSED);
});

it('times a TCP server out that accepts and never answers', function (): void {
    $port = gameOpsFakeGameServer('tcp', 'silent');
    $started = microtime(true);
    $result = gameOpsProbe(ServerKind::MinecraftJava, $port);

    expect($result->failure)->toBe(ProbeResult::FAILURE_TIMEOUT)
        ->and(microtime(true) - $started)->toBeLessThan(2.0);
});

it('probes many servers at once: dead ones cost one timeout, not one each', function (): void {
    $live = gameOpsFakeGameServer('udp', 'a2s');
    $targets = [new ProbeTarget(ServerKind::Cs2, '127.0.0.1', $live, 'static', '01TESTSERVER0000000000LIVE')];

    foreach (range(1, 6) as $i) {
        $port = gameOpsFakeGameServer($i % 2 === 0 ? 'udp' : 'tcp', 'silent');
        $targets[] = new ProbeTarget($i % 2 === 0 ? ServerKind::Cs2 : ServerKind::MinecraftJava, '127.0.0.1', $port, 'deployment', '01TESTSERVER000000000000D'.$i);
    }

    $started = microtime(true);
    $results = (new ProbeRound)->run($targets);
    $elapsed = microtime(true) - $started;

    expect($results)->toHaveCount(7)
        ->and($results['static:01TESTSERVER0000000000LIVE']->online)->toBeTrue()
        ->and($elapsed)->toBeLessThan(2.0);

    foreach (range(1, 6) as $i) {
        expect($results['deployment:01TESTSERVER000000000000D'.$i]->failure)->toBe(ProbeResult::FAILURE_TIMEOUT);
    }
});

it('cuts the round off at its budget', function (): void {
    config(['game-ops.status.probe_timeout' => 5.0, 'game-ops.status.round_budget' => 0.5]);
    $port = gameOpsFakeGameServer('udp', 'silent');

    $started = microtime(true);
    $result = gameOpsProbe(ServerKind::Cs2, $port);

    expect($result->failure)->toBe(ProbeResult::FAILURE_TIMEOUT)
        ->and(microtime(true) - $started)->toBeLessThan(1.5);
});

it('refuses addresses probes must not reach, and bad ports', function (): void {
    config(['game-ops.status.allow_private' => false]);

    foreach (['127.0.0.1', '10.0.0.5', '192.168.1.1', '169.254.169.254', '0.0.0.0', '', 'localhost.invalid.'] as $host) {
        expect(ProbeAddress::resolve($host))->toBeNull();
    }

    expect(ProbeAddress::resolve('93.184.216.34'))->toBe('93.184.216.34');

    $result = gameOpsProbe(ServerKind::Cs2, 27015, '127.0.0.1');
    expect($result->failure)->toBe(ProbeResult::FAILURE_BLOCKED);

    config(['game-ops.status.allow_private' => true]);
    expect(gameOpsProbe(ServerKind::Cs2, 0)->failure)->toBe(ProbeResult::FAILURE_BLOCKED);
});

it('cleans server text', function (): void {
    expect(Text::clean("§aHi\n\tthere§r  you\x00"))->toBe('Hi there you')
        ->and(Text::clean("bad \xFF utf8"))->toBeString()
        ->and(Text::clean('   '))->toBeNull()
        ->and(mb_strlen((string) Text::clean(str_repeat('x', 500))))->toBe(120);
});
