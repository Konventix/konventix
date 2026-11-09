<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Identity\Models\User;

/**
 * The player's server page in a real browser (#760): a ticket holder sees a
 * CS2 server with its Steam join link and a Minecraft address to copy, and
 * the page runs without a script error (the status refresh included).
 */
it('shows a ticket holder the event\'s servers with their join links', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $this->activateModule('game-ops', $brand);

    $eventId = (string) Str::ulid();
    event(new EventCreated(eventId: $eventId, brandId: $brandId, slug: 'browser-lan', name: 'Browser LAN', startsAt: '2026-11-20 10:00:00', endsAt: '2026-11-22 18:00:00', timezone: 'Europe/Berlin', predecessorEventId: null));
    event(new EventPublished(eventId: $eventId, brandId: $brandId, publishedAt: now()->toIso8601String()));

    foreach ([
        StaticServer::factory()->visible()->create(['name' => 'Hall A', 'host' => 'cs.sxlan.de', 'secrets' => ['rcon_password' => 'r', 'server_password' => 'pw1']]),
        StaticServer::factory()->minecraft()->visible()->create(['name' => 'Survival', 'host' => 'mc.sxlan.de']),
    ] as $server) {
        DB::table('game_ops_static_server_events')->insert(['id' => (string) Str::ulid(), 'brand_id' => $brandId, 'static_server_id' => $server->getKey(), 'event_id' => $eventId, 'created_at' => now(), 'updated_at' => now()]);
    }

    $holder = User::factory()->create();
    Admission::factory()->forRegistration((string) Str::ulid())->assigned((string) $holder->getKey())->create([
        'brand_id' => $brandId, 'event_id' => $eventId, 'buyer_user_id' => $holder->getKey(), 'role' => 'attendee',
    ]);

    $this->actingAs($holder);

    $page = browserOpen(browserUrl('/events/browser-lan/servers'));

    $page->assertSee('Hall A')
        ->assertSee('cs.sxlan.de:27015')
        ->assertSee('Survival')
        ->assertSee('mc.sxlan.de:25565')
        ->assertSee('Unknown')
        ->assertNoJavaScriptErrors();
});
