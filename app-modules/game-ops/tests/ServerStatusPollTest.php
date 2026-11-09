<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Actions\PruneServerSamples;
use Konventix\GameOps\Data\ServerHistoryData;
use Konventix\GameOps\Data\ServerStatusData;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\ServerSample;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\ProbeTarget;
use Konventix\GameOps\Status\ProbeTargetSource;
use Konventix\GameOps\Status\ServerStatusStore;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The poll round: targets in, cache and one sample per minute out, a brand
 * with GameOps off left alone, the history and its prune (#760, D-GOP-20,
 * D-GOP-24). The protocols are `ServerProbesTest`'s.
 */
beforeEach(function (): void {
    config([
        'game-ops.status.allow_private' => true,
        'game-ops.status.probe_timeout' => 0.6,
        'game-ops.status.round_budget' => 3.0,
    ]);
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    $this->targets = [];
    $this->app->bind(ProbeTargetSource::class, fn () => new class($this) implements ProbeTargetSource
    {
        public function __construct(private object $test) {}

        public function targets(): array
        {
            return $this->test->targets;
        }
    });
});

afterEach(fn () => gameOpsStopFakeGameServers());

function gameOpsStaticTarget(StaticServer $server, ServerKind $kind, int $port): ProbeTarget
{
    return new ProbeTarget($kind, '127.0.0.1', $port, 'static', (string) $server->getKey());
}

it('probes the targets, caches each status and writes the minute\'s sample', function (): void {
    $live = StaticServer::factory()->create(['name' => 'Hall A']);
    $dead = StaticServer::factory()->create(['name' => 'Hall B']);
    $this->targets = [
        gameOpsStaticTarget($live, ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s')),
        gameOpsStaticTarget($dead, ServerKind::MinecraftJava, gameOpsClosedPort('tcp')),
    ];

    $this->artisan('game-ops:poll-status')->expectsOutput('Probed 2 server(s).')->assertSuccessful();

    $status = app(ServerStatusStore::class)->get('static:'.$live->getKey());
    expect($status->online)->toBeTrue()
        ->and($status->players)->toBe(7)
        ->and($status->maxPlayers)->toBe(10)
        ->and($status->map)->toBe('de_mirage')
        ->and(app(ServerStatusStore::class)->get('static:'.$dead->getKey())->online)->toBeFalse();

    $sample = ServerSample::query()->where('target_id', $live->getKey())->sole();
    expect($sample->brand_id)->toBe($this->brand->getKey())
        ->and($sample->target_type)->toBe('static')
        ->and($sample->online)->toBeTrue()
        ->and($sample->players)->toBe(7)
        ->and($sample->minute->second)->toBe(0)
        ->and(ServerSample::query()->where('target_id', $dead->getKey())->sole()->online)->toBeFalse();

    // A second round in the same minute updates the row, it does not add one.
    $this->artisan('game-ops:poll-status')->assertSuccessful();
    expect(ServerSample::query()->count())->toBe(2);
});

it('reads statuses for a list of targets without touching a server, and unknown when nothing is cached', function (): void {
    $store = app(ServerStatusStore::class);

    expect($store->many(['static:01AAAAAAAAAAAAAAAAAAAAAAAA', 'deployment:01BBBBBBBBBBBBBBBBBBBBBBBB']))
        ->toBe(['static:01AAAAAAAAAAAAAAAAAAAAAAAA' => null, 'deployment:01BBBBBBBBBBBBBBBBBBBBBBBB' => null]);

    $this->targets = [gameOpsStaticTarget(StaticServer::factory()->create(), ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s'))];
    $this->artisan('game-ops:poll-status')->assertSuccessful();

    $key = ProbeRoundKey($this->targets[0]);
    expect($store->many([$key, 'static:01AAAAAAAAAAAAAAAAAAAAAAAA'])[$key]->online)->toBeTrue();

    // The entry expires: an unpolled server reads unknown, not stale "online".
    Cache::forget(ServerStatusStore::cacheKey($key));
    expect($store->get($key))->toBeNull();
});

function ProbeRoundKey(ProbeTarget $target): string
{
    return $target->sourceType.':'.$target->sourceId;
}

it('leaves a brand alone that switched the module off', function (): void {
    $server = StaticServer::factory()->create();
    $this->targets = [gameOpsStaticTarget($server, ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s'))];
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->artisan('game-ops:poll-status')->expectsOutput('Probed 0 server(s).')->assertSuccessful();

    expect(ServerSample::query()->count())->toBe(0)
        ->and(app(ServerStatusStore::class)->get('static:'.$server->getKey()))->toBeNull();
});

it('finishes a round with several dead targets within its time budget', function (): void {
    // The budget is lifted so it can't cut a serial round short and hide it:
    // eight silent targets cost about 0.6 s in parallel, about 4.8 s one
    // after another. The bound leaves room for a loaded CI runner.
    config(['game-ops.status.round_budget' => 10.0]);
    $this->targets = [gameOpsStaticTarget(StaticServer::factory()->create(), ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s'))];

    foreach (range(1, 8) as $i) {
        $this->targets[] = gameOpsStaticTarget(StaticServer::factory()->create(), $i % 2 === 0 ? ServerKind::Cs2 : ServerKind::MinecraftJava, gameOpsFakeGameServer($i % 2 === 0 ? 'udp' : 'tcp', 'silent'));
    }

    $started = microtime(true);
    $this->artisan('game-ops:poll-status')->assertSuccessful();
    $elapsed = microtime(true) - $started;

    // Nine targets, eight dead: about one probe timeout (0.6 s), not eight.
    expect($elapsed)->toBeLessThan(3.0)
        ->and(ServerSample::query()->where('online', true)->count())->toBe(1)
        ->and(ServerSample::query()->where('online', false)->count())->toBe(8);
});

it('counts probes by kind, brand and outcome and times the round', function (): void {
    $this->targets = [
        gameOpsStaticTarget(StaticServer::factory()->create(), ServerKind::Cs2, gameOpsFakeGameServer('udp', 'a2s')),
        gameOpsStaticTarget(StaticServer::factory()->create(), ServerKind::MinecraftJava, gameOpsClosedPort('tcp')),
        gameOpsStaticTarget(StaticServer::factory()->create(), ServerKind::MinecraftJava, gameOpsFakeGameServer('tcp', 'slp-notjson')),
    ];
    $slug = BrandSlugs::of($this->brand->getKey());

    $this->artisan('game-ops:poll-status')->assertSuccessful();

    expect(gameOpsMetricsRendered())
        ->toContain('konventix_game_ops_probes_total{kind="cs2",brand="'.$slug.'",outcome="online"} 1')
        ->toContain('konventix_game_ops_probes_total{kind="minecraft_java",brand="'.$slug.'",outcome="refused"} 1')
        ->toContain('konventix_game_ops_probes_total{kind="minecraft_java",brand="'.$slug.'",outcome="invalid"} 1')
        ->toContain('konventix_game_ops_probe_round_seconds_count 1');
});

it('is on the schedule every 30 seconds and survives a failing source', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'game-ops:poll-status'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->repeatSeconds)->toBe(30)
        ->and($event->withoutOverlapping)->toBeTrue();

    $this->app->bind(ProbeTargetSource::class, fn () => new class implements ProbeTargetSource
    {
        public function targets(): array
        {
            throw new RuntimeException('source down');
        }
    });

    $this->artisan('game-ops:poll-status')->assertFailed();
});

it('prunes samples older than the retention, and only those', function (): void {
    $server = StaticServer::factory()->create();
    $row = fn (CarbonImmutable $minute): array => ['id' => (string) Str::ulid(), 'brand_id' => $this->brand->getKey(), 'target_type' => 'static', 'target_id' => $server->getKey(), 'minute' => $minute, 'online' => true, 'players' => 3, 'max_players' => 10, 'latency_ms' => 20];
    ServerSample::query()->insert([
        $row(CarbonImmutable::now()->subDays(31)),
        $row(CarbonImmutable::now()->subDays(29)),
        $row(CarbonImmutable::now()->subMinutes(5)),
    ]);

    expect(gameOpsDispatch(PruneServerSamples::class))->toBe(1)
        ->and(ServerSample::query()->count())->toBe(2);

    config(['game-ops.status.history_retention_days' => 7]);
    expect(gameOpsDispatch(PruneServerSamples::class))->toBe(1)
        ->and(ServerSample::query()->count())->toBe(1);
});

it('turns samples into a player curve, outages and an uptime share', function (): void {
    $base = CarbonImmutable::parse('2026-11-20 18:00:00', 'UTC');
    $samples = collect();
    // 18:00-18:09 online with a rising count, 18:10-18:14 down, 18:15-18:19 online,
    // then a 40-minute hole (not polled), then 19:00-19:01 down and still down.
    foreach (range(0, 19) as $m) {
        $down = $m >= 10 && $m <= 14;
        $samples->push((new ServerSample)->forceFill(['minute' => $base->addMinutes($m), 'online' => ! $down, 'players' => $down ? null : $m, 'max_players' => $down ? null : 10, 'latency_ms' => $down ? null : 30]));
    }
    foreach ([60, 61] as $m) {
        $samples->push((new ServerSample)->forceFill(['minute' => $base->addMinutes($m), 'online' => false, 'players' => null, 'max_players' => null, 'latency_ms' => null]));
    }

    $history = ServerHistoryData::ofSamples($samples, $base, $base->addHours(2));

    expect($history->samples)->toBe(22)
        ->and($history->uptimePercent)->toBe(68.2)
        ->and($history->peakPlayers)->toBe(19)
        ->and($history->outages)->toHaveCount(2)
        ->and($history->outages[0]->minutes)->toBe(5)
        ->and($history->outages[0]->ongoing)->toBeFalse()
        ->and($history->outages[1]->minutes)->toBe(2)
        ->and($history->outages[1]->ongoing)->toBeTrue()
        ->and(count($history->points))->toBeLessThanOrEqual(ServerHistoryData::MAX_POINTS);

    // A long range is bucketed to a few hundred points.
    $long = ServerHistoryData::ofSamples($samples, $base->subDays(30), $base->addHours(2));
    expect(count($long->points))->toBeLessThanOrEqual(ServerHistoryData::MAX_POINTS)
        ->and($long->peakPlayers)->toBe(19);
});

it('shows a server\'s status and history in the console, behind manage-servers and the scope', function (): void {
    $server = StaticServer::factory()->create(['name' => 'Hall A']);
    $other = StaticServer::factory()->create(['name' => 'Hall B']);
    ServerSample::query()->insert([
        ['id' => (string) Str::ulid(), 'brand_id' => $this->brand->getKey(), 'target_type' => 'static', 'target_id' => $server->getKey(), 'minute' => now()->subMinutes(10)->startOfMinute(), 'online' => true, 'players' => 12, 'max_players' => 20, 'latency_ms' => 15],
        ['id' => (string) Str::ulid(), 'brand_id' => $this->brand->getKey(), 'target_type' => 'static', 'target_id' => $other->getKey(), 'minute' => now()->subMinutes(10)->startOfMinute(), 'online' => true, 'players' => 99, 'max_players' => 100, 'latency_ms' => 15],
    ]);
    [$operator, $admin] = gameOpsConsole($this->brand);
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);
    $url = "http://{$operator->admin_host}/admin/game-ops/servers/{$server->getKey()}/history";

    $this->actingAs($viewer)->get($url)->assertForbidden();

    $this->actingAs($admin)->get($url.'?range=7d')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/servers/History')
            ->where('server.name', 'Hall A')
            ->where('range', '7d')
            ->where('history.samples', 1)
            ->where('history.peakPlayers', 12)
            ->where('status', null));

    // An unknown range falls back to the default instead of failing.
    $this->actingAs($admin)->get($url.'?range=forever')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('range', '24h'));

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/servers/".Str::ulid().'/history')->assertNotFound();
});

it('puts a match server\'s cached status on the session page', function (): void {
    $game = Game::factory()->create();
    $session = gameOpsNamedSession($game);
    $deployment = gameOpsBookStaticServer(StaticServer::factory()->create(), $session);
    app(ServerStatusStore::class)->put('deployment:'.$deployment->getKey(), new ServerStatusData(true, 6, 10, 'de_nuke', '1.40', 'Match 1', 31, now()->toIso8601String()));
    [$operator, $admin] = gameOpsConsole($this->brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/game-ops/sessions/{$session->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('session.deployments.0.status.players', 6)
            ->where('session.deployments.0.status.map', 'de_nuke'));
});
