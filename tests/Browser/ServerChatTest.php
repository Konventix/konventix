<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\GameOps\Models\ServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * The console chat page that Minecraft and CS2 catalogue servers share (#760,
 * D-GOP-27) in a real browser: the same lines, the same reply box, and the
 * setup card of the kind (the plugin's token for Minecraft, the fun-server
 * state for CS2, never a secret).
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    seedDemoDataOncePerFileForTest($this, registrations: 12, events: 1, brands: 1);

    $this->brand = Brand::query()->where('name', 'Konventix Dev')->firstOrFail();
    $this->activateModule('game-ops', $this->brand);
});

/** @param array<string, mixed> $attributes */
function browserChatLine(StaticServer $server, array $attributes): void
{
    (new ServerChatLine)->forceFill([
        'brand_id' => $server->brand_id,
        'static_server_id' => $server->getKey(),
        'direction' => 'in',
        'said_at' => now(),
        'player_name' => 'Steve',
        'text' => 'gg',
        ...$attributes,
    ])->save();
}

it('shows a CS2 server\'s match chat, team chat and fun-server state on the shared chat page', function (): void {
    $server = StaticServer::factory()->fun()->create(['brand_id' => $this->brand->getKey(), 'name' => 'Fun Hall']);
    browserChatLine($server, ['player_name' => 'alpha1', 'text' => 'glhf from the match', 'source' => 'match', 'said_at' => now()->subMinutes(2)]);
    browserChatLine($server, ['player_name' => 'bravo2', 'text' => 'rush b quietly', 'is_team' => true, 'said_at' => now()->subMinute()]);
    browserChatLine($server, ['player_name' => 'Orga', 'text' => 'Start in 5', 'direction' => 'out']);

    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    $page = browserOpen(browserUrl("/admin/game-ops/servers/{$server->getKey()}/chat", 'admin.localhost'));

    $page->assertSee('Chat of Fun Hall')
        ->assertSee('glhf from the match')
        ->assertSee('rush b quietly')
        ->assertSee('Start in 5')
        ->assertSee('CS2 server chat')
        ->assertSee('Rotate log secret')
        ->assertSee('Not confirmed yet.')
        ->assertDontSee('kvxcs2_')
        ->assertNoJavaScriptErrors();

    $page->assertCount('[data-test="chat-match"]', 1)
        ->assertCount('[data-test="chat-team"]', 1)
        ->assertCount('[data-test="chat-line-out"]', 1)
        ->assertCount('[data-test="webhook-url"]', 0);
});

it('shows a plain CS2 server that the switch is off, and a Minecraft server its plugin setup, on the same page', function (): void {
    $plain = StaticServer::factory()->create(['brand_id' => $this->brand->getKey(), 'name' => 'Hall A']);
    $craft = StaticServer::factory()->minecraft()->create(['brand_id' => $this->brand->getKey(), 'name' => 'Craft A']);
    browserChatLine($craft, ['text' => 'creeper']);

    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    $page = browserOpen(browserUrl("/admin/game-ops/servers/{$plain->getKey()}/chat", 'admin.localhost'));
    $page->assertSee('Chat of Hall A')
        ->assertSee('No chat lines yet.')
        ->assertSee('Server chat outside matches is off.')
        ->assertNoJavaScriptErrors();

    $page = browserOpen(browserUrl("/admin/game-ops/servers/{$craft->getKey()}/chat", 'admin.localhost'));
    $page->assertSee('Chat of Craft A')
        ->assertSee('creeper')
        ->assertSee('Chat plugin')
        ->assertSee('Generate token')
        ->assertCount('[data-test="webhook-url"]', 1)
        ->assertNoJavaScriptErrors();
});
