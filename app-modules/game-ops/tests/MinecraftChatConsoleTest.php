<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Chat\MinecraftChatToken;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * A Minecraft server's chat in the console (#760, D-GOP-21): the token is
 * generated or rotated and shown once (never stored, never in a prop on a
 * later visit), the lines read newest last, the desk replies and hides, and
 * everything is behind manage-servers and the console scope.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->server = StaticServer::factory()->minecraft()->create(['name' => 'Craft A']);
    [$this->operator, $this->admin] = gameOpsConsole($this->brand);
    $this->base = "http://{$this->operator->admin_host}/admin/game-ops/servers/{$this->server->getKey()}/chat";
    gameOpsFakeRcon();
});

/** @param array<string, mixed> $attributes */
function gameOpsMcKeptLine(StaticServer $server, array $attributes = []): MinecraftChatLine
{
    $line = new MinecraftChatLine;
    $line->forceFill([
        'brand_id' => $server->brand_id,
        'static_server_id' => $server->getKey(),
        'direction' => 'in',
        'said_at' => now(),
        'player_name' => 'Steve',
        'text' => 'gg',
        ...$attributes,
    ])->save();

    return $line;
}

it('shows the recent lines newest last, the webhook URL and the token state, never the token or its hash', function (): void {
    gameOpsMcKeptLine($this->server, ['text' => 'second', 'said_at' => now()]);
    gameOpsMcKeptLine($this->server, ['text' => 'first', 'said_at' => now()->subMinute()]);

    $response = $this->actingAs($this->admin)->get($this->base);

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/game-ops/servers/Chat')
        ->where('server.name', 'Craft A')
        ->where('server.webhookUrl', rtrim((string) config('app.url'), '/').'/api/game-ops/webhooks/minecraft/'.$this->server->getKey())
        ->where('server.tokenSet', false)
        ->where('server.canReply', true)
        ->has('lines', 2)
        ->where('lines.0.text', 'first')
        ->where('lines.1.text', 'second')
        ->missing('server.chatTokenHash'));
});

it('generates the token once: flashed on the redirect, stored only as a hash, audited without it', function (): void {
    $response = $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/token");

    $response->assertRedirect($this->base)->assertSessionHas('inertia.flash_data.chatToken', fn (string $token): bool => str_starts_with($token, MinecraftChatToken::PREFIX));
    $token = session('inertia.flash_data.chatToken');

    $this->server->refresh();
    expect($this->server->chat_token_hash)->not->toBeNull()
        ->and($this->server->chat_token_rotated_at)->not->toBeNull();

    // Whatever the flash carried, the stored value is its hash and the
    // token is not on the next visit.
    expect(MinecraftChatToken::matches($token, $this->server->chat_token_hash))->toBeTrue();

    // The redirect's own visit carries it; the visit after that does not.
    expect($this->actingAs($this->admin)->get($this->base)->getContent())->toContain($token);
    // A real request starts with fresh scoped instances (Octane resets them);
    // this test app serves several in a row. Inertia's SSR state is scoped and
    // keeps the first page it rendered, so without the reset the next visit
    // would carry the previous visit's server-rendered markup, token included,
    // whenever an SSR process runs, as it does in CI.
    $this->app->forgetScopedInstances();
    $next = $this->actingAs($this->admin)->get($this->base);
    expect($next->getContent())->not->toContain((string) $this->server->chat_token_hash)->not->toContain($token);

    $entry = DB::table('audit_log_entries')->where('action', 'game-ops.server-chat-token-rotated')->sole();
    expect(json_encode($entry))->not->toContain($this->server->chat_token_hash);
});

it('rotating replaces the hash so the old token stops working', function (): void {
    $this->actingAs($this->admin)->post("{$this->base}/token");
    $first = $this->server->refresh()->chat_token_hash;

    $this->actingAs($this->admin)->post("{$this->base}/token");

    expect($this->server->refresh()->chat_token_hash)->not->toBe($first)
        ->and(DB::table('audit_log_entries')->where('action', 'game-ops.server-chat-token-rotated')->count())->toBe(2);
});

it('lists the last line received in the server list rows, and never the token', function (): void {
    $this->server->forceFill(['chat_token_hash' => MinecraftChatToken::hash('x'), 'chat_last_line_at' => now()])->save();

    $response = $this->actingAs($this->admin)->get("http://{$this->operator->admin_host}/admin/game-ops/servers");

    $response->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('servers.data.0.chatTokenSet', true)
        ->whereNot('servers.data.0.chatLastLineAt', null)
        ->missing('servers.data.0.chatTokenHash'));
    expect($response->getContent())->not->toContain(MinecraftChatToken::hash('x'));
});

it('replies in the game and keeps the answer as a desk line', function (): void {
    $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/reply", ['text' => 'Start in 5'])->assertRedirect($this->base);

    $line = MinecraftChatLine::withoutBrandScope()->sole();
    expect($line->direction)->toBe('out')->and($line->text)->toBe('Start in 5');

    $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/reply", ['text' => ''])->assertSessionHasErrors('text');
    $this->actingAs($this->admin)->from($this->base)->post("{$this->base}/reply", ['text' => str_repeat('x', 257)])->assertSessionHasErrors('text');
});

it('hides a line: the console shows no text, the row stays, and it is audited by id', function (): void {
    $line = gameOpsMcKeptLine($this->server, ['text' => 'bad words']);

    $this->actingAs($this->admin)->post("{$this->base}/{$line->getKey()}/hide")->assertRedirect();

    expect($line->refresh()->hidden_at)->not->toBeNull();

    $response = $this->actingAs($this->admin)->get($this->base);
    $response->assertInertia(fn (AssertableInertia $page) => $page->where('lines.0.isHidden', true)->where('lines.0.text', null));
    expect($response->getContent())->not->toContain('bad words');

    $entry = DB::table('audit_log_entries')->where('action', 'game-ops.server-chat-line-hidden')->sole();
    expect(json_encode($entry))->not->toContain('bad words');
});

it('answers 403 without manage-servers on every route', function (): void {
    $line = gameOpsMcKeptLine($this->server);
    [, $viewer] = gameOpsConsoleOperator($this->brand, ['platform.access-admin', 'game-ops.view-sessions']);

    $this->actingAs($viewer)->get($this->base)->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/token")->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/reply", ['text' => 'hi'])->assertForbidden();
    $this->actingAs($viewer)->post("{$this->base}/{$line->getKey()}/hide")->assertForbidden();

    expect($this->server->refresh()->chat_token_hash)->toBeNull()
        ->and($line->refresh()->hidden_at)->toBeNull();
});

it('answers 404 for a CS2 server, an unknown line, and while GameOps is off', function (): void {
    $cs2 = StaticServer::factory()->create();
    $cs2Base = "http://{$this->operator->admin_host}/admin/game-ops/servers/{$cs2->getKey()}/chat";

    $this->actingAs($this->admin)->get($cs2Base)->assertNotFound();
    $this->actingAs($this->admin)->post("{$cs2Base}/token")->assertNotFound();
    $this->actingAs($this->admin)->post("{$this->base}/01JUNKNOWN0000000000000000/hide")->assertNotFound();

    $this->app->forgetScopedInstances();
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('game-ops'));

    $this->actingAs($this->admin)->get($this->base)->assertNotFound();
});

it('does not hand a stranger brand\'s server to the console', function (): void {
    $foreign = Brand::factory()->create();
    $row = new StaticServer;
    $row->forceFill([
        'brand_id' => $foreign->getKey(), 'name' => 'Foreign', 'kind' => 'minecraft_java', 'host' => 'h.example', 'port' => 25565, 'rcon_port' => 25575,
        'is_enabled' => true, 'is_visible' => false,
    ])->save();

    $this->actingAs($this->admin)->get("http://{$this->operator->admin_host}/admin/game-ops/servers/{$row->getKey()}/chat")->assertNotFound();
});
