<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Models\Event;
use Konventix\GameOps\Actions\AttachManualServer;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Jobs\AbortHandlerMatch;
use Konventix\GameOps\Jobs\ConfigureMatch;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\EventSummary;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\StaticServerOptionsQuery;
use Konventix\GameOps\Servers\ProbeTarget;
use Konventix\GameOps\Servers\ServerTargets;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * Server kinds, event assignments and the probe list (#760, D-GOP-18/19):
 * a Minecraft entry is only registered, a CS2 one keeps working as before,
 * and `ServerTargets` names what the status poller probes.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->brandId = (string) $this->brand->getKey();
});

/** An event of the brand in context, as the console's event list knows it. */
function gameOpsKindsEvent(): string
{
    return (string) Event::factory()->create()->getKey();
}

/** Event's own announcements, the only way GameOps learns an event. */
function gameOpsKindsAnnounce(string $brandId, string $startsAt, string $state = 'published', ?string $eventId = null): string
{
    $eventId ??= (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: $brandId,
        slug: 'lan-'.strtolower(substr($eventId, -6)),
        name: 'SXLan '.substr($eventId, -4),
        startsAt: $startsAt,
        endsAt: CarbonImmutable::parse($startsAt)->addDays(2)->format('Y-m-d H:i:s'),
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    if ($state === 'running') {
        event(new EventStarted(eventId: $eventId, brandId: $brandId, startedAt: now()->toIso8601String()));
    } else {
        event(new EventPublished(eventId: $eventId, brandId: $brandId, publishedAt: now()->toIso8601String()));
    }

    return $eventId;
}

it('defaults a new server to CS2 and keeps every existing behaviour', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

    expect($server->kind)->toBe(ServerKind::Cs2)
        ->and($server->rcon_port)->toBeNull()
        ->and($server->is_visible)->toBeFalse()
        ->and($server->tv_port)->toBe(27020);
});

it('registers a Minecraft server without a TV port or join password and with an RCON port', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput([
        'kind' => 'minecraft_java',
        'port' => 25565,
        'tvPort' => 27020,
        'serverPassword' => 'must-not-be-kept',
        'gameId' => null,
    ]));

    expect($server->kind)->toBe(ServerKind::MinecraftJava)
        ->and($server->tv_port)->toBeNull()
        ->and($server->rcon_port)->toBe(25575)
        ->and($server->secret('rcon_password'))->toBe('rcon-secret-1')
        ->and($server->hasSecret('server_password'))->toBeFalse()
        ->and($server->has_server_password)->toBeFalse();

    $moved = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['kind' => 'minecraft_java', 'port' => 25565, 'rconPort' => 25580, 'rconPassword' => null]), $server);

    expect($moved->rcon_port)->toBe(25580)
        ->and($moved->hasSecret('rcon_password'))->toBeFalse('the RCON port is part of the endpoint a stored password belongs to');
});

it('keeps a Minecraft RCON password when only the game port changes, and drops it for a new host or RCON port (#763)', function (): void {
    $base = ['kind' => 'minecraft_java', 'host' => 'mc.sxlan.de', 'port' => 25565, 'rconPort' => 25575, 'gameId' => null];
    $create = fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput([...$base, 'name' => 'MC '.Str::random(6)]));
    $resave = fn (StaticServer $server, array $changes) => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput([...$base, 'name' => $server->name, 'rconPassword' => null, ...$changes]), $server);

    $kept = $resave($create(), ['port' => 27015]);
    expect($kept->port)->toBe(27015)
        ->and($kept->secret('rcon_password'))->toBe('rcon-secret-1')
        ->and($kept->secretsDropped)->toBe([]);

    $host = $resave($create(), ['host' => 'other.sxlan.de']);
    expect($host->hasSecret('rcon_password'))->toBeFalse()
        ->and($host->secretsDropped)->toBe(['rcon_password']);

    $rconPort = $resave($create(), ['rconPort' => 25580]);
    expect($rconPort->hasSecret('rcon_password'))->toBeFalse()
        ->and($rconPort->secretsDropped)->toBe(['rcon_password']);
});

it('still drops the secrets of a CS2 server when its game port changes (#763)', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());
    $moved = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['port' => 27016, 'rconPassword' => null, 'serverPassword' => null]), $server);

    expect($moved->hasSecret('rcon_password'))->toBeFalse()
        ->and($moved->hasSecret('server_password'))->toBeFalse()
        ->and($moved->secretsDropped)->toBe(['rcon_password', 'server_password']);
});

it('does not report a secret the person cleared themselves as dropped by the move (#763)', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());
    $cleared = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['rconPassword' => null, 'serverPassword' => null, 'clearRconPassword' => true, 'clearServerPassword' => true]), $server);

    expect($cleared->hasSecret('rcon_password'))->toBeFalse()->and($cleared->secretsDropped)->toBe([]);
});

it('tells the person in the console when saving dropped a secret, and says nothing of the kind otherwise (#763)', function (): void {
    [$operator, $admin] = gameOpsConsole($this->brand);
    $base = "http://{$operator->admin_host}/admin/game-ops/servers";
    $fields = ['name' => 'Survival', 'kind' => 'minecraft_java', 'host' => 'mc.sxlan.de', 'port' => 25565, 'rconPort' => 25575, 'gameId' => null, 'tvPort' => null];

    $this->actingAs($admin)->post($base, ['brand_id' => $this->brandId, ...$fields, 'rconPassword' => 'console-rcon'])->assertRedirect();
    $server = StaticServer::withoutBrandScope()->where('name', 'Survival')->firstOrFail();

    $this->actingAs($admin)->put("$base/{$server->getKey()}", [...$fields, 'port' => 27015])
        ->assertSessionHas('inertia.flash_data.toast', fn (array $toast): bool => $toast['type'] === 'success');

    $this->actingAs($admin)->put("$base/{$server->getKey()}", [...$fields, 'port' => 27015, 'host' => 'elsewhere.sxlan.de'])
        ->assertSessionHas('inertia.flash_data.toast', fn (array $toast): bool => $toast['type'] === 'warning' && str_contains($toast['message'], 'RCON'));
});

it('assigns a server to events of its brand, replaces the list and keeps it when none is sent', function (): void {
    $a = gameOpsKindsEvent();
    $b = gameOpsKindsEvent();

    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['eventIds' => [$a, $b, $a], 'isVisible' => true]));
    $assigned = fn (): array => DB::table('game_ops_static_server_events')->where('static_server_id', $server->getKey())->orderBy('event_id')->pluck('event_id')->all();

    expect($assigned())->toBe([min($a, $b), max($a, $b)])
        ->and($server->refresh()->is_visible)->toBeTrue();

    // A client that predates the fields neither unassigns nor hides.
    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['notes' => 'Edited']), $server);
    expect($assigned())->toHaveCount(2)->and($server->refresh()->is_visible)->toBeTrue();

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['eventIds' => [$b], 'isVisible' => false]), $server);
    expect($assigned())->toBe([$b])->and($server->refresh()->is_visible)->toBeFalse();

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['eventIds' => []]), $server);
    expect($assigned())->toBe([]);
});

it('refuses an event of another brand or one that does not exist', function (): void {
    $other = Brand::factory()->create();
    $foreign = (string) Event::factory()->create(['brand_id' => $other->getKey()])->getKey();

    foreach ([$foreign, (string) Str::ulid()] as $eventId) {
        expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['eventIds' => [$eventId]])))
            ->toThrow(ValidationException::class);
    }

    expect(StaticServer::withoutBrandScope()->count())->toBe(0);
});

it('does not let a server that a match holds change its kind', function (): void {
    $game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    $server = StaticServer::factory()->create();
    gameOpsBookStaticServer($server, gameOpsNamedSession($game));

    expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['kind' => 'minecraft_java']), $server))
        ->toThrow(ValidationException::class);

    expect($server->refresh()->kind)->toBe(ServerKind::Cs2);
});

it('offers only CS2 servers to the desk and refuses to attach a Minecraft one', function (): void {
    Queue::fake([ConfigureMatch::class, AbortHandlerMatch::class]);
    $game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    StaticServer::factory()->create(['name' => 'Hall A']);
    $minecraft = StaticServer::factory()->minecraft()->create(['name' => 'Survival']);

    $names = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))
        ->query(StaticServerOptionsQuery::class, $this->brandId, (string) $game->getKey())
        ->pluck('name')->all();

    expect($names)->toBe(['Hall A']);

    expect(fn () => gameOpsDispatch(AttachManualServer::class, gameOpsNamedSession($game), null, (string) $minecraft->getKey()))
        ->toThrow(ValidationException::class);
});

it('projects an event from Event\'s announcements', function (): void {
    $eventId = gameOpsKindsAnnounce($this->brandId, '2026-11-20 10:00:00');

    $summary = EventSummary::withoutBrandScope()->where('event_id', $eventId)->firstOrFail();

    expect($summary->state)->toBe('published')
        ->and($summary->timezone)->toBe('Europe/Berlin')
        ->and($summary->starts_at)->toBe('2026-11-20 10:00:00')
        ->and($summary->isPlayable())->toBeTrue();

    event(new EventStarted(eventId: $eventId, brandId: $this->brandId, startedAt: now()->toIso8601String()));
    expect($summary->refresh()->state)->toBe('running');
});

describe('ServerTargets', function (): void {
    beforeEach(function (): void {
        $this->now = CarbonImmutable::parse('2026-11-20 08:00:00', 'Europe/Berlin');
        $this->assign = function (StaticServer $server, string $eventId): void {
            DB::table('game_ops_static_server_events')->insert([
                'id' => (string) Str::ulid(), 'brand_id' => $this->brandId, 'static_server_id' => $server->getKey(),
                'event_id' => $eventId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
    });

    it('lists enabled servers of an event that is running or starts within a day', function (): void {
        $soon = gameOpsKindsAnnounce($this->brandId, '2026-11-21 06:00:00');
        $far = gameOpsKindsAnnounce($this->brandId, '2026-11-25 10:00:00');
        $running = gameOpsKindsAnnounce($this->brandId, '2026-11-18 10:00:00', 'running');

        $cs = StaticServer::factory()->create(['name' => 'Soon', 'host' => '10.0.0.1']);
        $mc = StaticServer::factory()->minecraft()->create(['name' => 'Mine', 'host' => '10.0.0.2']);
        $later = StaticServer::factory()->create(['name' => 'Later', 'host' => '10.0.0.3']);
        $off = StaticServer::factory()->disabled()->create(['name' => 'Off', 'host' => '10.0.0.4']);
        $loose = StaticServer::factory()->create(['name' => 'Loose', 'host' => '10.0.0.5']);
        ($this->assign)($cs, $soon);
        ($this->assign)($mc, $running);
        ($this->assign)($later, $far);
        ($this->assign)($off, $soon);

        $targets = collect((new ServerTargets)->current($this->now))->keyBy('sourceId');

        expect($targets->keys()->sort()->values()->all())->toBe(collect([$cs, $mc])->map(fn ($s) => (string) $s->getKey())->sort()->values()->all())
            ->and($targets[(string) $cs->getKey()])->toBeInstanceOf(ProbeTarget::class)
            ->and($targets[(string) $cs->getKey()]->kind)->toBe(ServerKind::Cs2)
            ->and($targets[(string) $cs->getKey()]->sourceType)->toBe('static')
            ->and($targets[(string) $mc->getKey()]->kind)->toBe(ServerKind::MinecraftJava)
            ->and($targets[(string) $mc->getKey()]->port)->toBe(25565)
            ->and($targets->has((string) $loose->getKey()))->toBeFalse();
    });

    it('lists live deployments once, a catalogue server first', function (): void {
        $game = Game::factory()->create(['name' => 'Counter-Strike 2']);
        $soon = gameOpsKindsAnnounce($this->brandId, '2026-11-20 12:00:00');
        $server = StaticServer::factory()->create(['host' => '10.0.0.1', 'port' => 27015]);
        ($this->assign)($server, $soon);

        $copy = gameOpsBookStaticServer($server, gameOpsNamedSession($game));
        $spawn = Deployment::factory()->ready()->create(['match_session_id' => gameOpsNamedSession($game)->getKey()]);
        Deployment::factory()->create(['match_session_id' => gameOpsNamedSession($game)->getKey(), 'state' => DeploymentState::Allocating]);
        Deployment::factory()->inUse()->create(['match_session_id' => gameOpsNamedSession($game)->getKey(), 'state' => DeploymentState::Released]);

        $targets = collect((new ServerTargets)->current($this->now));

        expect($targets->pluck('sourceType', 'sourceId')->all())->toBe([
            (string) $server->getKey() => 'static',
            (string) $spawn->getKey() => 'deployment',
        ])->and($targets->contains(fn (ProbeTarget $t): bool => $t->sourceId === (string) $copy->getKey()))->toBeFalse()
            ->and($targets->firstWhere('sourceType', 'deployment')->kind)->toBe(ServerKind::Cs2)
            ->and($targets->firstWhere('sourceType', 'deployment')->host)->toBe('10.99.142.111');
    });
});

it('takes the kind, the RCON port, the events and the switch through the token API, and never returns a password', function (): void {
    [$operator, , $secret] = apiTokenFor(['game-ops.manage-servers']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $this->activateModule('game-ops', $brand);
    $eventId = (string) Event::factory()->create()->getKey();

    $response = $this->postJson(apiUrl('brands/sxlan/servers'), [
        'name' => 'Survival', 'kind' => 'minecraft_java', 'host' => 'mc.sxlan.de', 'port' => 25565, 'rconPort' => 25575,
        'rconPassword' => 'api-planted-rcon', 'eventIds' => [$eventId], 'isVisible' => true,
    ], apiHeaders($secret))->assertCreated()
        ->assertJsonPath('data.kind', 'minecraft_java')
        ->assertJsonPath('data.rconPort', 25575)
        ->assertJsonPath('data.eventIds', [$eventId])
        ->assertJsonPath('data.isVisible', true)
        ->assertJsonPath('data.status', null)
        ->assertJsonPath('data.rconPasswordSet', true);

    expect($response->getContent())->not->toContain('api-planted-rcon');

    $this->postJson(apiUrl('brands/sxlan/servers'), ['name' => 'Bad', 'host' => 'h.sxlan.de', 'port' => 27015, 'eventIds' => ['not-a-ulid']], apiHeaders($secret))
        ->assertUnprocessable();
});

it('saves a Minecraft server from the console and lists the brand\'s events for the picker', function (): void {
    $eventId = gameOpsKindsEvent();
    [$operator, $admin] = gameOpsConsole($this->brand);
    $base = "http://{$operator->admin_host}/admin/game-ops/servers";

    $this->actingAs($admin)->post($base, [
        'brand_id' => $this->brandId, 'name' => 'Survival', 'kind' => 'minecraft_java', 'host' => 'mc.sxlan.de', 'port' => 25565,
        'rconPort' => 25575, 'rconPassword' => 'console-rcon', 'eventIds' => [$eventId], 'isVisible' => true, 'gameId' => null, 'tvPort' => null,
    ])->assertRedirect();

    $server = StaticServer::withoutBrandScope()->where('name', 'Survival')->firstOrFail();

    expect($server->kind)->toBe(ServerKind::MinecraftJava)->and($server->is_visible)->toBeTrue();

    $this->actingAs($admin)->get($base)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('events.0.id', $eventId)
        ->where('servers.data.0.kind', 'minecraft_java')
        ->where('servers.data.0.eventIds', [$eventId])
        ->where('servers.data.0.status', null)
        ->missing('servers.data.0.secrets'));
});
