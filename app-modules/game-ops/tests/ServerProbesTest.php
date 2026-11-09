<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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
    // Six silent servers at a 1 s timeout: in parallel about 1 s, one after
    // another about 6 s. The round budget is lifted out of the way so it
    // can't cut a serial round short and hide it, and the bound leaves room
    // for a loaded CI runner (a 2 s bound under the 3 s budget failed there
    // at 3.4 s while still telling nothing apart).
    config(['game-ops.status.round_budget' => 10.0]);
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
        ->and($elapsed)->toBeLessThan(4.0);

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

it('refuses private, reserved and loopback addresses unless a listed CIDR allows them', function (): void {
    config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '']);

    foreach (['127.0.0.1', '10.0.0.5', '192.168.1.1', '169.254.169.254', '0.0.0.0', '::1', 'fe80::1', 'fd00::5', '::ffff:10.0.0.5', '', 'localhost.invalid.'] as $host) {
        expect(ProbeAddress::resolve($host))->toBeNull();
    }

    expect(ProbeAddress::resolve('93.184.216.34'))->toBe('93.184.216.34')
        ->and(ProbeAddress::resolve('2606:2800:220:1:248:1893:25c8:1946'))->toBe('2606:2800:220:1:248:1893:25c8:1946');

    $result = gameOpsProbe(ServerKind::Cs2, 27015, '127.0.0.1');
    expect($result->failure)->toBe(ProbeResult::FAILURE_BLOCKED);

    config(['game-ops.status.allow_private' => true]);
    expect(gameOpsProbe(ServerKind::Cs2, 0)->failure)->toBe(ProbeResult::FAILURE_BLOCKED);
});

it('probes a private address inside a listed CIDR and nothing else private', function (): void {
    config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '10.20.0.0/16, fd12:3456::/32']);

    expect(ProbeAddress::resolve('10.20.5.7'))->toBe('10.20.5.7')
        ->and(ProbeAddress::resolve('10.20.255.255'))->toBe('10.20.255.255')
        ->and(ProbeAddress::resolve('10.21.0.1'))->toBeNull()
        ->and(ProbeAddress::resolve('10.19.255.255'))->toBeNull()
        ->and(ProbeAddress::resolve('192.168.1.1'))->toBeNull()
        ->and(ProbeAddress::resolve('fd12:3456:1::9'))->toBe('fd12:3456:1::9')
        ->and(ProbeAddress::resolve('fd12:3457::1'))->toBeNull()
        // An IPv4-mapped address is judged as the IPv4 it stands for.
        ->and(ProbeAddress::resolve('::ffff:10.20.1.1'))->toBe('::ffff:10.20.1.1')
        ->and(ProbeAddress::resolve('::ffff:10.21.1.1'))->toBeNull();
});

it('allows the MetalLB game server pool through two /27 entries', function (): void {
    config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '10.99.142.96/27,10.99.142.128/27']);

    foreach (['10.99.142.110', '10.99.142.111', '10.99.142.150', '10.99.142.96', '10.99.142.159'] as $ip) {
        expect(ProbeAddress::resolve($ip))->toBe($ip);
    }

    foreach (['10.99.142.95', '10.99.142.160', '10.99.1.5'] as $ip) {
        expect(ProbeAddress::resolve($ip))->toBeNull();
    }
});

it('never probes loopback, link-local or unspecified addresses, whatever is listed', function (): void {
    config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '0.0.0.0/0, 127.0.0.0/8, 169.254.0.0/16, ::/0']);

    foreach (['127.0.0.1', '127.9.9.9', '169.254.169.254', '0.0.0.0', '::1', '::', 'fe80::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254'] as $host) {
        expect(ProbeAddress::resolve($host))->toBeNull($host);
    }

    // The rest of the world is inside 0.0.0.0/0 and passes.
    expect(ProbeAddress::resolve('10.1.2.3'))->toBe('10.1.2.3');
});

it('ignores a malformed CIDR and says so once', function (): void {
    config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => 'nonsense, 10.0.0.0/33, 10.0.0.0/x, 10.30.0.0/16, 10.0.0.1']);
    Log::spy();

    expect(ProbeAddress::cidrs())->toHaveCount(1)
        ->and(ProbeAddress::resolve('10.30.1.1'))->toBe('10.30.1.1');

    ProbeAddress::warnAboutInvalid();

    Log::shouldHaveReceived('warning')->once();
});

it('probes a host only if every address it resolves to is allowed', function (): void {
    config(['game-ops.status.allow_private' => false, 'game-ops.status.allow_cidrs' => '10.20.0.0/16']);
    // The resolver's cache stands in for DNS: one name, one allowed and one cluster address.
    Cache::put('game-ops:status:dns:mixed.example', ['10.20.0.5', '10.96.0.1'], 60);
    Cache::put('game-ops:status:dns:clean.example', ['10.20.0.5', '10.20.0.6'], 60);

    expect(ProbeAddress::resolve('mixed.example'))->toBeNull()
        ->and(ProbeAddress::resolve('clean.example'))->toBe('10.20.0.5');
});

it('cleans server text', function (): void {
    expect(Text::clean("§aHi\n\tthere§r  you\x00"))->toBe('Hi there you')
        ->and(Text::clean("bad \xFF utf8"))->toBeString()
        ->and(Text::clean('   '))->toBeNull()
        ->and(mb_strlen((string) Text::clean(str_repeat('x', 500))))->toBe(120);
});
