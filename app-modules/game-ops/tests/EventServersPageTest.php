<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\GameOps\Data\ServerStatusData;
use Konventix\GameOps\Enums\DeploymentState;
use Konventix\GameOps\Models\Deployment;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Queries\EventServersQuery;
use Konventix\GameOps\Servers\JoinLinks;
use Konventix\GameOps\Status\ServerStatusStore;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;

/**
 * The player's server page (#760, D-GOP-19): only a signed-in holder of a
 * live ticket sees a server, with the join password; everybody else is told
 * the page needs a ticket and gets nothing, not even in the Inertia props.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->brandId = (string) $this->brand->getKey();
    $this->activateModule('game-ops', $this->brand);
    $this->eventId = (string) Str::ulid();
    $this->slug = 'lan-'.strtolower(substr($this->eventId, -6));

    event(new EventCreated(
        eventId: $this->eventId, brandId: $this->brandId, slug: $this->slug, name: 'SXLan 2026',
        startsAt: '2026-11-20 10:00:00', endsAt: '2026-11-22 18:00:00', timezone: 'Europe/Berlin', predecessorEventId: null,
    ));
    event(new EventPublished(eventId: $this->eventId, brandId: $this->brandId, publishedAt: now()->toIso8601String()));

    $assign = function (StaticServer $server): StaticServer {
        DB::table('game_ops_static_server_events')->insert([
            'id' => (string) Str::ulid(), 'brand_id' => $this->brandId, 'static_server_id' => $server->getKey(),
            'event_id' => $this->eventId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $server;
    };

    $this->cs = $assign(StaticServer::factory()->visible()->create(['name' => 'Hall A', 'host' => 'cs.sxlan.de', 'secrets' => ['rcon_password' => 'rcon-hidden-1', 'server_password' => 'join pass/1']]));
    $this->mc = $assign(StaticServer::factory()->minecraft()->visible()->create(['name' => 'Survival', 'host' => 'mc.sxlan.de']));
    $assign(StaticServer::factory()->create(['name' => 'Hidden one']));
    $assign(StaticServer::factory()->visible()->disabled()->create(['name' => 'Switched off']));
    StaticServer::factory()->visible()->create(['name' => 'Other event']);

    $this->ticketHolder = User::factory()->create();
    $admission = Admission::factory()->forRegistration((string) Str::ulid())->assigned((string) $this->ticketHolder->getKey())->create([
        'brand_id' => $this->brandId, 'event_id' => $this->eventId, 'buyer_user_id' => $this->ticketHolder->getKey(), 'role' => 'attendee',
    ]);
    $this->admission = $admission;
    $this->url = "/events/{$this->slug}/servers";
});

it('shows a ticket holder the visible servers with join links, the password only in their own payload', function (): void {
    $this->actingAs($this->ticketHolder)->get($this->url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('game-ops/EventServers')
        ->where('page.hasTicket', true)
        ->where('page.eventName', 'SXLan 2026')
        ->has('page.servers', 2)
        ->where('page.servers.0.name', 'Hall A')
        ->where('page.servers.0.kind', 'cs2')
        ->where('page.servers.0.status', null)
        ->where('page.servers.0.join.address', 'cs.sxlan.de:27015')
        ->where('page.servers.0.join.connectUrl', 'steam://connect/cs.sxlan.de:27015/join%20pass%2F1')
        ->where('page.servers.0.join.tvUrl', 'steam://connect/cs.sxlan.de:27020')
        ->where('page.servers.1.name', 'Survival')
        ->where('page.servers.1.join.address', 'mc.sxlan.de:25565')
        ->where('page.servers.1.join.connectUrl', null)
        ->where('page.servers.1.join.password', null));
});

it('never puts an RCON password into the page, the feed or the page source', function (): void {
    $page = $this->actingAs($this->ticketHolder)->get($this->url);
    $feed = $this->actingAs($this->ticketHolder)->getJson("{$this->url}/feed")->assertOk();

    expect($page->getContent())->not->toContain('rcon-hidden-1')
        ->and($feed->getContent())->not->toContain('rcon-hidden-1')
        ->and($feed->json('servers.0.join.connectUrl'))->toContain('steam://connect/cs.sxlan.de:27015/');
});

it('tells a visitor and a person without a ticket that the page needs one, with no server in the payload', function (): void {
    $stranger = User::factory()->create();

    foreach ([null, $stranger] as $viewer) {
        $request = $viewer === null ? $this : $this->actingAs($viewer);
        $response = $request->get($this->url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.hasTicket', false)
            ->where('page.servers', [])
            ->where('page.matchServers', [])
            ->where('page.pollSeconds', null));

        foreach (['cs.sxlan.de', 'mc.sxlan.de', 'join%20pass', 'Hall A', 'rcon-hidden-1'] as $secret) {
            expect($response->getContent())->not->toContain($secret);
        }

        auth()->logout();
    }

    $this->get("{$this->url}/feed")->assertOk()->assertJsonPath('servers', [])->assertJsonPath('hasTicket', false);
});

it('stops showing servers once the ticket is revoked', function (): void {
    $this->admission->forceFill(['state' => AdmissionState::Revoked])->save();

    $this->actingAs($this->ticketHolder)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('page.hasTicket', false)->where('page.servers', []));
});

it('is a 404 for an event that is not published, unknown, or of another brand', function (): void {
    $draft = (string) Str::ulid();
    event(new EventCreated(eventId: $draft, brandId: $this->brandId, slug: 'draft-lan', name: 'Draft', startsAt: '2026-12-01 10:00:00', endsAt: '2026-12-02 10:00:00', timezone: 'Europe/Berlin', predecessorEventId: null));

    $this->actingAs($this->ticketHolder)->get('/events/draft-lan/servers')->assertNotFound();
    $this->actingAs($this->ticketHolder)->get('/events/nothing-here/servers')->assertNotFound();

    $other = Brand::factory()->create();
    $foreign = (string) Str::ulid();
    event(new EventCreated(eventId: $foreign, brandId: (string) $other->getKey(), slug: 'foreign-lan', name: 'Foreign', startsAt: '2026-12-01 10:00:00', endsAt: '2026-12-02 10:00:00', timezone: 'Europe/Berlin', predecessorEventId: null));
    event(new EventPublished(eventId: $foreign, brandId: (string) $other->getKey(), publishedAt: now()->toIso8601String()));

    $this->actingAs($this->ticketHolder)->get('/events/foreign-lan/servers')->assertNotFound();
});

it('lists the spectator link of a running match server for ticket holders, and nothing of its password', function (): void {
    $game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    $session = gameOpsNamedSession($game, 'Rocket', 'Aqua');
    $session->forceFill(['event_id' => $this->eventId])->save();
    Deployment::factory()->ready()->create(['match_session_id' => $session->getKey(), 'host' => 'match.sxlan.de', 'port' => 27016, 'tv_port' => 27021, 'state' => DeploymentState::InUse]);

    $this->actingAs($this->ticketHolder)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->has('page.matchServers', 1)
        ->where('page.matchServers.0.label', 'Rocket vs Aqua')
        ->where('page.matchServers.0.tvUrl', 'steam://connect/match.sxlan.de:27021'));

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page->where('page.matchServers', []));
});

it('builds links with the password encoded and none without one', function (): void {
    expect(JoinLinks::steam('h.example', 27015, 'a/b c'))->toBe('steam://connect/h.example:27015/a%2Fb%20c')
        ->and(JoinLinks::steam('h.example', 27015))->toBe('steam://connect/h.example:27015')
        ->and(JoinLinks::steam('h.example', 27015, ''))->toBe('steam://connect/h.example:27015');
});

it('takes the page to the hub as a link only while the event has a visible server', function (): void {
    // The hub link asks the same Query the page reads.
    $query = app(ActionDispatcher::class)
        ->as(Actor::fromPrincipal($this->ticketHolder))
        ->query(EventServersQuery::class, $this->eventId);

    expect($query->exists())->toBeTrue();

    StaticServer::query()->update(['is_visible' => false]);
    expect($query->exists())->toBeFalse();
});

it('shows the cached status to a ticket holder, and nothing of it to anyone else (#760)', function (): void {
    $store = app(ServerStatusStore::class);
    $store->put('static:'.$this->cs->getKey(), new ServerStatusData(true, 12, 16, 'de_inferno', '1.40', 'Hall A', 9, now()->toIso8601String()));
    $game = Game::factory()->create(['name' => 'Counter-Strike 2']);
    $session = gameOpsNamedSession($game, 'Rocket', 'Aqua');
    $session->forceFill(['event_id' => $this->eventId])->save();
    $deployment = Deployment::factory()->ready()->create(['match_session_id' => $session->getKey(), 'host' => 'match.sxlan.de', 'port' => 27016, 'tv_port' => 27021, 'state' => DeploymentState::InUse]);
    $store->put('deployment:'.$deployment->getKey(), new ServerStatusData(true, 4, 10, 'de_nuke', '1.40', null, 20, now()->toIso8601String()));

    $this->actingAs($this->ticketHolder)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('page.servers.0.status.players', 12)
        ->where('page.servers.0.status.map', 'de_inferno')
        ->where('page.servers.1.status', null)
        ->where('page.matchServers.0.status.players', 4));

    $this->actingAs($this->ticketHolder)->get("{$this->url}/feed")->assertOk()->assertJsonPath('servers.0.status.players', 12);

    // A real request starts with fresh scoped instances (Octane resets them);
    // this test app serves several in a row. Inertia's SSR state is scoped
    // and remembers the first page it rendered, so without the reset the
    // next page carries the holder's server-rendered markup, and CI, which
    // runs an SSR process, saw the holder's map in the stranger's HTML.
    $this->app->forgetScopedInstances();
    $stranger = User::factory()->create();
    $response = $this->actingAs($stranger)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page->where('page.servers', [])->where('page.matchServers', []));
    expect($response->getContent())->not->toContain('de_inferno')->not->toContain('de_nuke');
    auth()->logout();
    $this->get("{$this->url}/feed")->assertOk()->assertJsonPath('servers', []);
});
