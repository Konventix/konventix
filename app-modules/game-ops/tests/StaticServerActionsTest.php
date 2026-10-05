<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\DeleteStaticServer;
use Konventix\GameOps\Actions\ReleaseDeployment;
use Konventix\GameOps\Actions\SaveStaticServer;
use Konventix\GameOps\Actions\ToggleStaticServer;
use Konventix\GameOps\Data\StaticServerRowData;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\StaticServersQuery;
use Konventix\GameOps\Servers\StaticServerUsage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Events\ActionAuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * The static server catalogue (spec B12): a brand's hand-run servers with
 * write-only secrets. Every write is an AuthorizingAction reached through
 * the dispatcher (D-GOP-15); these tests run them as a named system actor
 * the way jobs do, plus the denial for a person without the capability.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->brandId = (string) $this->brand->getKey();
});

it('creates a catalogue server with its secrets encrypted at rest', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

    expect($server->brand_id)->toBe($this->brandId)
        ->and($server->name)->toBe('Hall A')
        ->and($server->is_enabled)->toBeTrue()
        ->and($server->port)->toBe(27015)
        ->and($server->tv_port)->toBe(27020)
        ->and($server->notes)->toBe('Behind the stage')
        ->and($server->secret('rcon_password'))->toBe('rcon-secret-1')
        ->and($server->secret('server_password'))->toBe('join-secret-1');

    $raw = (string) DB::table('game_ops_static_servers')->where('id', $server->getKey())->value('secrets');

    expect($raw)->not->toContain('rcon-secret-1');
    expect($raw)->not->toContain('join-secret-1');
});

it('keeps a stored secret on a blank save, replaces a typed one and clears on request', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

    // The browser never had the secrets, so it sends them blank: both stay.
    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['rconPassword' => '', 'serverPassword' => null, 'notes' => 'Moved to hall B']), $server);
    $server->refresh();

    expect($server->notes)->toBe('Moved to hall B')
        ->and($server->secret('rcon_password'))->toBe('rcon-secret-1')
        ->and($server->secret('server_password'))->toBe('join-secret-1');

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['rconPassword' => 'rcon-secret-2', 'serverPassword' => null, 'clearServerPassword' => true]), $server);
    $server->refresh();

    expect($server->secret('rcon_password'))->toBe('rcon-secret-2')
        ->and($server->hasSecret('server_password'))->toBeFalse();

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['rconPassword' => null, 'serverPassword' => null, 'clearRconPassword' => true]), $server);

    expect($server->refresh()->hasSecret('rcon_password'))->toBeFalse()
        ->and(DB::table('game_ops_static_servers')->where('id', $server->getKey())->value('secrets'))->toBeNull();
});

it('forgets a blank secret when the address moves', function (array $change): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput([...$change, 'rconPassword' => null, 'serverPassword' => null]), $server);
    $server->refresh();

    // A stored secret belongs to the endpoint it was entered for: nobody can
    // repoint the server at their own host and have TMT2 send it the RCON
    // password it still holds.
    expect($server->hasSecret('rcon_password'))->toBeFalse()
        ->and($server->hasSecret('server_password'))->toBeFalse();
})->with([
    'host' => [['host' => '10.99.1.6']],
    'port' => [['port' => 27016]],
]);

it('stores a secret typed again for the new address, and keeps the others when only name, TV port or notes change', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['host' => '10.99.1.6', 'rconPassword' => 'rcon-secret-3', 'serverPassword' => null]), $server);
    $server->refresh();

    expect($server->host)->toBe('10.99.1.6')
        ->and($server->secret('rcon_password'))->toBe('rcon-secret-3')
        ->and($server->hasSecret('server_password'))->toBeFalse();

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['host' => '10.99.1.6', 'name' => 'Hall A (renamed)', 'tvPort' => null, 'notes' => null, 'rconPassword' => null, 'serverPassword' => null]), $server);
    $server->refresh();

    expect($server->name)->toBe('Hall A (renamed)')
        ->and($server->tv_port)->toBeNull()
        ->and($server->notes)->toBeNull()
        ->and($server->secret('rcon_password'))->toBe('rcon-secret-3');
});

it('refuses a second server of the same name in a brand, but not in another brand', function (): void {
    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput());

    expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['host' => '10.99.1.9'])))
        ->toThrow(ValidationException::class, 'This brand already has a server with that name.');

    $other = Brand::factory()->create();
    $copy = gameOpsDispatch(SaveStaticServer::class, (string) $other->getKey(), gameOpsStaticServerInput());

    expect($copy->brand_id)->toBe((string) $other->getKey());
});

it('turns a duplicate name that slips in between the check and the insert into the same refusal', function (): void {
    $armed = true;
    $brandId = $this->brandId;

    // The concurrent create: another request lands the same name after
    // `guardName` looked and before this insert runs.
    StaticServer::creating(function () use (&$armed, $brandId): void {
        if (! $armed) {
            return;
        }

        $armed = false;

        DB::table('game_ops_static_servers')->insert([
            'id' => (string) Str::ulid(),
            'brand_id' => $brandId,
            'name' => 'Hall A',
            'host' => '10.99.9.9',
            'port' => 27015,
            'is_enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    try {
        gameOpsDispatch(SaveStaticServer::class, $brandId, gameOpsStaticServerInput());
        $this->fail('The duplicate was not refused.');
    } catch (ValidationException $refused) {
        expect($refused->errors())->toBe(['name' => ['This brand already has a server with that name.']]);
    }
});

it('does not swallow a unique violation that is not the name', function (): void {
    $violation = new UniqueConstraintViolationException('pgsql', 'insert into x', [], new RuntimeException('duplicate key value violates unique constraint "something_else"'));

    expect(SaveStaticServer::isNameCollision($violation))->toBeFalse()
        ->and(SaveStaticServer::isNameCollision(new UniqueConstraintViolationException('pgsql', 'insert into x', [], new RuntimeException('duplicate key value violates unique constraint "game_ops_static_servers_brand_id_name_unique"'))))->toBeTrue();
});

it('keeps the secret-set flags in step with the secrets, and a list needs no decryption', function (): void {
    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['serverPassword' => null]));

    expect(DB::table('game_ops_static_servers')->where('id', $server->getKey())->first(['has_rcon_password', 'has_server_password']))
        ->has_rcon_password->toBeTrue()
        ->has_server_password->toBeFalse();

    gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['rconPassword' => '', 'serverPassword' => 'join-2', 'clearRconPassword' => true]), $server);

    expect(DB::table('game_ops_static_servers')->where('id', $server->getKey())->first(['has_rcon_password', 'has_server_password']))
        ->has_rcon_password->toBeFalse()
        ->has_server_password->toBeTrue();

    // A blob that cannot be decrypted proves the list never opens it.
    DB::table('game_ops_static_servers')->where('id', $server->getKey())->update(['secrets' => 'not-a-payload']);

    $row = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))
        ->query(StaticServersQuery::class, [$this->brandId])
        ->get()
        ->map(fn (StaticServer $model): StaticServerRowData => StaticServerRowData::ofModel($model, []))
        ->first();

    expect($row->rconPasswordSet)->toBeFalse()
        ->and($row->serverPasswordSet)->toBeTrue();
});

it('backfills the secret flags from raw rows and survives a blob that cannot be decrypted', function (): void {
    $good = StaticServer::factory()->create(['name' => 'Good', 'secrets' => ['rcon_password' => 'r']]);
    $corrupt = StaticServer::factory()->create(['name' => 'Corrupt']);
    DB::table('game_ops_static_servers')->where('id', $corrupt->getKey())->update(['secrets' => 'not-a-payload']);

    // The state before the migration: no flag columns.
    Schema::dropColumns('game_ops_static_servers', ['has_rcon_password', 'has_server_password']);

    $migration = require base_path('app-modules/game-ops/database/migrations/2026_10_06_220000_add_secret_flags_to_game_ops_static_servers.php');
    $migration->up();

    $flags = fn (StaticServer $server) => DB::table('game_ops_static_servers')->where('id', $server->getKey())->first(['has_rcon_password', 'has_server_password']);

    expect($flags($good))->has_rcon_password->toBeTrue()->has_server_password->toBeFalse()
        ->and($flags($corrupt))->has_rcon_password->toBeFalse()->has_server_password->toBeFalse();
});

it('accepts a game of the brand and refuses a game of another brand', function (): void {
    $own = Game::factory()->create();
    $other = Brand::factory()->create();
    $this->withBrand($other);
    $foreign = Game::factory()->create();
    $this->withBrand($this->brand);

    $server = gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['gameId' => (string) $own->getKey()]));

    expect($server->game_id)->toBe((string) $own->getKey());

    expect(fn () => gameOpsDispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['name' => 'Hall B', 'gameId' => (string) $foreign->getKey()])))
        ->toThrow(ValidationException::class, 'Choose a game of this brand.');
});

it('enables and disables a server', function (): void {
    $server = StaticServer::factory()->create();

    gameOpsDispatch(ToggleStaticServer::class, $server, false);
    expect($server->refresh()->is_enabled)->toBeFalse();

    gameOpsDispatch(ToggleStaticServer::class, $server, true);
    expect($server->refresh()->is_enabled)->toBeTrue();
});

it('deletes a free server, keeps the history of the deployments that used it, and refuses while one is attached', function (): void {
    $server = StaticServer::factory()->create(['name' => 'Hall A']);
    $session = gameOpsNamedSession(Game::factory()->create(), 'Rocket', 'Aqua');
    $deployment = gameOpsBookStaticServer($server, $session);

    expect(fn () => gameOpsDispatch(DeleteStaticServer::class, $server))
        ->toThrow(ValidationException::class, 'This server is attached to Rocket vs Aqua and cannot be deleted.');
    expect(StaticServer::withoutBrandScope()->whereKey($server->getKey())->exists())->toBeTrue();

    gameOpsDispatch(ReleaseDeployment::class, $deployment);
    gameOpsDispatch(DeleteStaticServer::class, $server);

    expect(StaticServer::withoutBrandScope()->whereKey($server->getKey())->exists())->toBeFalse()
        ->and(DB::table('game_ops_deployments')->where('id', $deployment->getKey())->exists())->toBeTrue()
        ->and(DB::table('game_ops_deployments')->where('id', $deployment->getKey())->value('static_server_id'))->toBeNull();
});

it('lists the servers of the given brands with their game and the match that holds them', function (): void {
    $cs2 = Game::factory()->create(['name' => 'Counter-Strike 2']);
    StaticServer::factory()->create(['name' => 'A free', 'game_id' => $cs2->getKey()]);
    $busy = StaticServer::factory()->create(['name' => 'B busy']);
    $done = StaticServer::factory()->create(['name' => 'C done']);
    $session = gameOpsNamedSession($cs2, 'Rocket', 'Aqua');
    gameOpsBookStaticServer($busy, $session);
    gameOpsBookStaticServer($done, gameOpsNamedSession($cs2), DeploymentState::Released);

    $this->withBrand(Brand::factory()->create());
    StaticServer::factory()->create(['name' => 'Z foreign']);
    $this->withBrand($this->brand);

    $rows = app(ActionDispatcher::class)->as(Actor::system('game-ops:test'))
        ->query(StaticServersQuery::class, [$this->brandId])
        ->orderBy('game_ops_static_servers.name')
        ->get();

    $attributes = $rows->map(fn (StaticServer $row): array => $row->getAttributes())->values()->all();

    expect($rows->pluck('name')->all())->toBe(['A free', 'B busy', 'C done'])
        ->and($attributes[0]['game_name'])->toBe('Counter-Strike 2')
        ->and($attributes[0]['in_use_session_id'])->toBeNull()
        ->and($attributes[1]['in_use_session_id'])->toBe($session->getKey())
        ->and(StaticServerUsage::label($attributes[1]['in_use_sides']))->toBe('Rocket vs Aqua')
        ->and($attributes[2]['in_use_session_id'])->toBeNull();
});

it('denies a person without manage-servers, audited, on every write and on the read', function (): void {
    $server = StaticServer::factory()->create();
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);
    Event::fake([ActionAuthorizationDenied::class]);
    $this->actingAs($viewer);
    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(SaveStaticServer::class, $this->brandId, gameOpsStaticServerInput(['name' => 'Hall B'])))->toThrow(AuthorizationDenied::class);
    expect(fn () => $dispatcher->dispatch(ToggleStaticServer::class, $server, false))->toThrow(AuthorizationDenied::class);
    expect(fn () => $dispatcher->dispatch(DeleteStaticServer::class, $server))->toThrow(AuthorizationDenied::class);
    expect(fn () => $dispatcher->query(StaticServersQuery::class, [$this->brandId]))->toThrow(AuthorizationDenied::class);

    Event::assertDispatched(ActionAuthorizationDenied::class, fn (ActionAuthorizationDenied $event): bool => $event->actionClass === SaveStaticServer::class && $event->capability === 'game-ops.manage-servers');
    expect($server->refresh()->is_enabled)->toBeTrue();
});
