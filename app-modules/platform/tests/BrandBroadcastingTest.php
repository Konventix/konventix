<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Konventix\Community\Broadcasting\RoomChannel;
use Konventix\Community\Models\Room;
use Konventix\Competition\Board\Broadcasting\BoardChannel;
use Konventix\Identity\Models\User;
use Konventix\Platform\Http\Middleware\ResolveBrand;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Realtime\BrandBroadcasting;

/**
 * ADR-0025: current brand ⇒ current brand's Reverb app. A broadcast fired
 * while brand A is resolved must be signed with brand A's credentials — the
 * one mistake a per-brand process could not express, pinned here instead.
 */
beforeEach(function (): void {
    Route::middleware(ResolveBrand::class)
        ->get('/broadcast-probe', fn (): array => [
            'key' => config('broadcasting.connections.reverb.key'),
            'app_id' => config('broadcasting.connections.reverb.app_id'),
        ]);
});

it('signs broadcasts with the resolved brand\'s reverb credentials', function (): void {
    $brand = Brand::factory()->withDomain('sxlan.test')->create();

    $this->get('http://sxlan.test/broadcast-probe')
        ->assertOk()
        ->assertJson([
            'key' => $brand->reverb_app_key,
            'app_id' => $brand->getKey(),
        ]);
});

it('switches credentials when a different brand is resolved', function (): void {
    $first = Brand::factory()->withDomain('first.test')->create();
    $second = Brand::factory()->withDomain('second.test')->create();

    $this->get('http://first.test/broadcast-probe')
        ->assertJson(['key' => $first->reverb_app_key]);

    $this->get('http://second.test/broadcast-probe')
        ->assertJson(['key' => $second->reverb_app_key, 'app_id' => $second->getKey()]);
});

it('no longer shares inline theme tokens with the root template', function (): void {
    // ADR-0074: the theme travels as a stylesheet file chosen from the shared
    // `themeSelection` prop; the pre-v3 `brandTokens` view share is gone.
    Route::middleware(ResolveBrand::class)
        ->get('/token-probe', fn (): array => ['shared' => view()->shared('brandTokens')]);

    Brand::factory()
        ->withDomain('themed.test')
        ->create(['theme_tokens' => ['accent' => 'hsl(210 90% 45%)']]);

    $this->get('http://themed.test/token-probe')
        ->assertOk()
        ->assertExactJson(['shared' => null]);
});

// #346: `apply()` used to call `BroadcastManager::purge('reverb')` to force a
// rebuild of the Pusher client, which discards the whole PusherBroadcaster
// instance — the registered channels on it, `routes/channels.php`'s two
// among them, are gone with it. phpunit.xml sets BROADCAST_CONNECTION=null,
// so this application booted with 'null' as the default and routes/
// channels.php registered its channels there, not on 'reverb' — flipping the
// default and re-requiring the same file here is what actually puts
// Community's and the notification bell's channels on the 'reverb'
// connection this test then exercises, exactly as production's
// BROADCAST_CONNECTION=reverb does at boot.
it('keeps the registered channels when a brand\'s credentials are applied', function (): void {
    config(['broadcasting.default' => 'reverb']);
    require base_path('routes/channels.php');

    Broadcast::channel('probe.{id}', fn (): bool => true);

    $brand = Brand::factory()->create();

    app(BrandBroadcasting::class)->useBrand($brand);

    $patterns = Broadcast::connection('reverb')->getChannels()->keys()->all();

    expect($patterns)
        ->toContain('probe.{id}')
        ->toContain(RoomChannel::PATTERN)
        ->toContain('Konventix.Identity.Models.User.{id}');
});

// The operator's own repro: an admitted participant's subscription to the
// shoutbox's room channel through the real `/broadcasting/auth` route,
// after `ResolveBrand` has already called `useBrand()` once for this
// request. Before the fix this 403'd on every brand host, on every private
// channel, because the purge left nothing registered to match against
// (Broadcaster::verifyUserCanAccessChannel(), Broadcaster.php:129) even
// though RoomChannel::join() itself would have returned true.
it('authorises an admitted person for the room channel through the broadcast controller after useBrand', function (): void {
    config(['broadcasting.default' => 'reverb']);
    require base_path('routes/channels.php');

    $brand = Brand::factory()->withDomain('community-auth.test')->create();
    $this->withBrand($brand);
    $this->activateModule('community', $brand);

    $eventId = (string) Str::ulid();
    $room = Room::factory()->create(['subject_id' => $eventId]);

    $admitted = User::factory()->create();
    event(hubAdmitted($brand->getKey(), $admitted->id, $eventId));
    $this->actingAs($admitted);

    $this->post('http://community-auth.test/broadcasting/auth', [
        'channel_name' => 'private-'.RoomChannel::nameFor($room->id),
        'socket_id' => '123.456',
    ])->assertOk();
});

// #374 D-RVB-04: the operator console's connection exists beside the brand
// one now. A brand host must still sign with the brand's own application,
// and must still refuse the board channel, which only the operator
// connection knows.
it('keeps signing brand-host subscriptions with the brand\'s own app', function (): void {
    config(['broadcasting.default' => 'reverb']);
    require base_path('routes/channels.php');

    $brand = Brand::factory()->withDomain('bell-auth.test')->create();
    $user = User::factory()->create();

    $auth = $this->actingAs($user)->postJson('http://bell-auth.test/broadcasting/auth', [
        'channel_name' => 'private-Konventix.Identity.Models.User.'.$user->getKey(),
        'socket_id' => '123.456',
    ])->assertOk()->json('auth');

    expect($auth)->toStartWith($brand->reverb_app_key.':');

    $this->actingAs($user)->postJson('http://bell-auth.test/broadcasting/auth', [
        'channel_name' => 'private-'.BoardChannel::nameFor((string) Str::ulid()),
        'socket_id' => '123.456',
    ])->assertForbidden();
});
