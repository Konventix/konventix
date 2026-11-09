<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\GameOps\Models\ServerSample;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * A static server's status history through the token API (#760): the console
 * history's Query and Data, behind `game-ops.manage-servers`, brand-scoped.
 * Helper names are prefixed `historyApi`.
 */
function historyApiWorld(?array $permissions = null): array
{
    [$operator, , $secret] = apiTokenFor($permissions ?? ['game-ops.manage-servers']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('game-ops', $brand);

    return ['secret' => $secret, 'brand' => $brand];
}

function historyApiSample(Brand $brand, StaticServer $server, int $minutesAgo, bool $online, ?int $players): void
{
    ServerSample::query()->insert(['id' => (string) Str::ulid(), 'brand_id' => $brand->getKey(), 'target_type' => 'static', 'target_id' => $server->getKey(), 'minute' => now()->subMinutes($minutesAgo)->startOfMinute(), 'online' => $online, 'players' => $players, 'max_players' => $online ? 20 : null, 'latency_ms' => $online ? 12 : null]);
}

it('reads the history of a server: curve, outages and uptime', function (): void {
    ['secret' => $secret, 'brand' => $brand] = historyApiWorld();
    $server = StaticServer::factory()->create();
    historyApiSample($brand, $server, 30, true, 4);
    historyApiSample($brand, $server, 20, false, null);
    historyApiSample($brand, $server, 19, false, null);
    historyApiSample($brand, $server, 10, true, 9);

    $this->getJson(apiUrl("brands/sxlan/servers/{$server->getKey()}/history"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.samples', 4)
        ->assertJsonPath('data.peakPlayers', 9)
        ->assertJsonPath('data.uptimePercent', 50)
        ->assertJsonCount(1, 'data.outages')
        ->assertJsonPath('data.outages.0.minutes', 2)
        ->assertJsonPath('data.outages.0.ongoing', false);

    // A narrower window leaves the older samples out.
    $this->getJson(apiUrl("brands/sxlan/servers/{$server->getKey()}/history?hours=1"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.samples', 4);
});

it('refuses without manage-servers', function (): void {
    ['secret' => $secret] = historyApiWorld(['game-ops.view-sessions']);
    $server = StaticServer::factory()->create();

    $this->getJson(apiUrl("brands/sxlan/servers/{$server->getKey()}/history"), apiHeaders($secret))->assertForbidden();
});

it('answers 404 for a server that is not the brand\'s', function (): void {
    ['secret' => $secret] = historyApiWorld();
    $stranger = Brand::factory()->create(['slug' => 'other']);
    $foreign = StaticServer::withoutBrandScope()->forceCreate(['brand_id' => $stranger->getKey(), 'name' => 'Theirs', 'host' => '10.0.0.9', 'port' => 27015, 'is_enabled' => true]);

    $this->getJson(apiUrl("brands/sxlan/servers/{$foreign->getKey()}/history"), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/sxlan/servers/'.Str::ulid().'/history'), apiHeaders($secret))->assertNotFound();
});
