<?php

declare(strict_types=1);

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Health\WaitingRoomCheck;
use Konventix\Commerce\Jobs\AdmitWaitingRoomBatch;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\WaitingRoom\AdmitFromWaitingRoom;
use Konventix\Commerce\WaitingRoom\ClientCookie;
use Konventix\Commerce\WaitingRoom\NetworkKey;
use Konventix\Commerce\WaitingRoom\TicketCookie;
use Konventix\Commerce\WaitingRoom\TicketHandoff;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Identity\Models\User;
use Konventix\Platform\Cookies\CookieRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The waiting room (ADR-0047 point 5): a Redis (array, in tests — see
 * phpunit.xml) queue, a signed ticket cookie, and `CommerceWaitingRoomGate`
 * behind `ensure-brand` + `ensure-waiting-room` on `/shop`.
 * Helper names prefixed `waitingRoom*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function waitingRoomBrandOperator(Brand $brand): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());

    PermissionModel::query()->firstOrCreate(['name' => 'commerce.manage-products', 'guard_name' => 'web']);

    $role = Role::query()->create(['name' => 'Shop Manager', 'guard_name' => 'web', 'brand_id' => $brand->getKey()]);
    $role->givePermissionTo('commerce.manage-products');

    $user = User::factory()->create();
    $user->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $user;
}

/**
 * @return array{0: Operator, 1: User}
 */
function waitingRoomConsoleOperator(): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.waiting-room.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'platform.view-brands', 'commerce.manage-waiting-room'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Console Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'platform.view-brands', 'commerce.manage-waiting-room']);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

function waitingRoomCookieValue($response, Brand $brand): ?string
{
    return $response->getCookie(TicketCookie::name($brand->getKey()))?->getValue();
}

it('redirects a newcomer to the waiting room and sets the ticket cookie', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = $this->get('/shop');

    $response->assertRedirectContains('/waiting-room');

    $cookieValue = waitingRoomCookieValue($response, $brand);
    expect($cookieValue)->not->toBeNull()
        ->and(TicketCookie::parse($cookieValue))->not->toBeNull();
});

it('positions tickets 1..n in arrival order', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $first = $this->get('/shop');
    $second = $this->get('/shop');
    $third = $this->get('/shop');

    $store = app(WaitingRoomStore::class);
    $firstId = TicketCookie::parse(waitingRoomCookieValue($first, $brand));
    $secondId = TicketCookie::parse(waitingRoomCookieValue($second, $brand));
    $thirdId = TicketCookie::parse(waitingRoomCookieValue($third, $brand));

    expect($store->positionOf($brand->getKey(), $firstId))->toBe(1)
        ->and($store->positionOf($brand->getKey(), $secondId))->toBe(2)
        ->and($store->positionOf($brand->getKey(), $thirdId))->toBe(3);
});

it('admits from the head of the queue, letting the admitted ticket through while the next one still waits', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $first = $this->get('/shop');
    $second = $this->get('/shop');

    $firstCookie = waitingRoomCookieValue($first, $brand);
    $secondCookie = waitingRoomCookieValue($second, $brand);

    $admitted = app(AdmitFromWaitingRoom::class)->handle($brand, 1);
    expect($admitted)->toBe(1);

    $this->withCookie(TicketCookie::name($brand->getKey()), $firstCookie)
        ->get('/shop')
        ->assertOk();

    $this->withCookie(TicketCookie::name($brand->getKey()), $secondCookie)
        ->get('/shop')
        ->assertRedirectContains('/waiting-room');
});

it('lets an admission expire after the settings TTL', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    WaitingRoomSettings::factory()->create(['admission_ttl_minutes' => 5]);

    $response = $this->get('/shop');
    $cookieValue = waitingRoomCookieValue($response, $brand);

    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/shop')
        ->assertOk();

    Carbon::setTestNow(now()->addMinutes(6));

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/shop')
        ->assertRedirectContains('/waiting-room');

    Carbon::setTestNow();
});

it('passes through when the waiting room feature is off', function (): void {
    $brand = $this->withBrand();

    $this->get('/shop')->assertOk();
});

it('ignores a forged cookie and issues a new ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    // Right shape (id.signature), wrong signature.
    $forged = ((string) Str::ulid()).'.0000000000000000000000000000000000000000000000000000000000000000';

    $response = $this->withCookie(TicketCookie::name($brand->getKey()), $forged)->get('/shop');

    $response->assertRedirectContains('/waiting-room');

    $newTicketId = TicketCookie::parse(waitingRoomCookieValue($response, $brand));
    expect($newTicketId)->not->toBeNull()
        ->and(explode('.', $forged)[0])->not->toBe($newTicketId);
});

it('gives the same signed-in user the same ticket on a second visit', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $user = User::factory()->create();

    $first = $this->actingAs($user)->get('/shop');
    $firstId = TicketCookie::parse(waitingRoomCookieValue($first, $brand));

    // No cookie carried over — the user mapping alone must resolve to the
    // same ticket.
    $second = $this->actingAs($user)->get('/shop');
    $secondId = TicketCookie::parse(waitingRoomCookieValue($second, $brand));

    expect($firstId)->not->toBeNull()
        ->and($secondId)->toBe($firstId);
});

it('re-queues a signed-in user instead of handing back their stale ticket once its admission has expired', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    WaitingRoomSettings::factory()->create(['admission_ttl_minutes' => 5]);
    $user = User::factory()->create();

    $first = $this->actingAs($user)->get('/shop');
    $firstId = TicketCookie::parse(waitingRoomCookieValue($first, $brand));

    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    $store = app(WaitingRoomStore::class);
    expect($store->isAdmitted($brand->getKey(), $firstId))->toBeTrue();

    Carbon::setTestNow(now()->addMinutes(6));

    // No cookie carried over, and the admission has expired: the stale
    // ticket (no longer queued, no longer admitted) must not come back —
    // the user is enqueued again instead.
    $second = $this->actingAs($user)->get('/shop');
    $secondId = TicketCookie::parse(waitingRoomCookieValue($second, $brand));

    expect($secondId)->not->toBeNull()
        ->and($secondId)->not->toBe($firstId)
        ->and($store->positionOf($brand->getKey(), $secondId))->toBe(1);

    Carbon::setTestNow();
});

it('still passes an admitted, unexpired signed-in user through without disturbing their ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $user = User::factory()->create();

    $first = $this->actingAs($user)->get('/shop');
    $firstId = TicketCookie::parse(waitingRoomCookieValue($first, $brand));

    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    // No cookie carried over — the user mapping resolves the still-valid
    // admission, and the request passes straight through.
    $this->actingAs($user)->get('/shop')->assertOk();

    $store = app(WaitingRoomStore::class);
    expect($store->ticketForUser($brand->getKey(), (string) $user->getAuthIdentifier()))->toBe($firstId)
        ->and($store->isAdmitted($brand->getKey(), $firstId))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| A client that keeps no cookie, and the refusal when the cap is spent (#221)
|--------------------------------------------------------------------------
|
| Laravel's test client carries no cookie from one call to the next unless
| a test hands it one with `withCookie()`, so a plain sequence of `get()`
| calls IS a cookie-less client — which is what made the old capping test
| below pass while demonstrating the bug rather than the fix.
*/

/**
 * Follows redirects the way `curl -L` does — no cookie jar — and returns
 * every response it collected, so a test can assert both where the walk
 * ended and how many hops it took to get there.
 *
 * @return list<TestResponse>
 */
function waitingRoomWalk($test, string $url, int $maxHops = 10): array
{
    $responses = [];

    for ($hop = 0; $hop < $maxHops; $hop++) {
        $response = $test->get($url);
        $responses[] = $response;

        if (! $response->baseResponse->isRedirect()) {
            return $responses;
        }

        $url = (string) $response->headers->get('Location');
    }

    return $responses;
}

it('spends one ticket on a cookie-less walk of the shop instead of looping through the whole hourly budget', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $walk = waitingRoomWalk($this, '/shop');

    // `/shop` -> `/waiting-room?ticket=...`, and that is the end of it.
    expect($walk)->toHaveCount(2);
    end($walk)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('waiting-room/Show')
        ->where('position', 1));

    // The whole point: one ticket, not five. A second walk is a second
    // arrival and may legitimately cost a second ticket — what must never
    // happen again is one walk eating the hour.
    expect(app(WaitingRoomStore::class)->depth($brand->getKey()))->toBe(1);
});

it('starts a cookie-less walk from the waiting room page itself without spending more than one ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    // `/waiting-room` -> `/shop` -> `/waiting-room?ticket=...`: three hops,
    // one ticket, and it terminates.
    $walk = waitingRoomWalk($this, '/waiting-room');

    expect($walk)->toHaveCount(3);
    end($walk)->assertOk();
    expect(app(WaitingRoomStore::class)->depth($brand->getKey()))->toBe(1);
});

it('prefers the ticket cookie over the handoff token, so an ordinary browser is unaffected', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $first = $this->get('/shop');
    $firstId = TicketCookie::parse(waitingRoomCookieValue($first, $brand));

    $second = $this->get('/shop');
    $secondId = TicketCookie::parse(waitingRoomCookieValue($second, $brand));

    // The second visitor's handoff token on the URL, the first visitor's
    // cookie in the jar: the cookie wins and the page reports position 1.
    $this->withCookie(TicketCookie::name($brand->getKey()), waitingRoomCookieValue($first, $brand))
        ->get('/waiting-room?'.TicketHandoff::QUERY_PARAMETER.'='.TicketHandoff::issue($secondId))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('waiting-room/Show')
            ->where('position', 1));

    expect($firstId)->not->toBe($secondId);
});

it('ignores a forged handoff token and sends the visitor back to the shop', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $ticketId = TicketCookie::parse(waitingRoomCookieValue($this->get('/shop'), $brand));

    // A real ticket id, a signature that is not ours.
    $forged = $ticketId.'.0000000000000000000000000000000000000000000000000000000000000000';

    $this->get('/waiting-room?'.TicketHandoff::QUERY_PARAMETER.'='.$forged)
        ->assertRedirect(route('commerce.shop.index'));

    expect(TicketHandoff::parse($forged))->toBeNull()
        ->and(TicketHandoff::parse(TicketHandoff::issue($ticketId)))->toBe($ticketId);
});

it('never lets a handoff token open the door the cookie opens', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $ticketId = TicketCookie::parse(waitingRoomCookieValue($this->get('/shop'), $brand));
    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    // Admitted, and the token proves it on the holding page — but the gate
    // reads cookies only, so the token cannot walk anyone into `/shop`.
    $this->get('/shop?'.TicketHandoff::QUERY_PARAMETER.'='.TicketHandoff::issue($ticketId))
        ->assertRedirectContains('/waiting-room');
});

/**
 * #133: a LAN party is one NAT address, so the real cap counts per browser
 * (the signed `wr_client` cookie, `commerce.waiting_room.client_cap`, 5 an
 * hour) and the per-IP counter is only a ceiling for arrivals that bring no
 * such cookie (`ip_cap`, 200 an hour). The test client keeps no cookie jar,
 * so a browser that keeps its cookie is `withCookie(ClientCookie::NAME, …)`,
 * which persists for the rest of the test. The ticket cookie is never
 * carried, so every request here is a new arrival that costs a ticket.
 */
function waitingRoomClientCookie($response): ?string
{
    return $response->getCookie(ClientCookie::NAME)?->getValue();
}

/**
 * One browser's hour: a cookie-less first arrival that is handed its
 * `wr_client`, four more arrivals carrying it, and the sixth refused.
 * Returns the refused response.
 */
function waitingRoomSpendOneBrowser($test): TestResponse
{
    // Arrival 1, no cookie: IP counter 1, client counter 1, cookie issued.
    $first = $test->get('/shop');
    $first->assertRedirectContains('/waiting-room');
    $clientCookie = waitingRoomClientCookie($first);
    expect($clientCookie)->not->toBeNull();

    $test->withCookie(ClientCookie::NAME, $clientCookie);

    // Arrivals 2..5 carry the cookie: the IP counter stays at 1, the client
    // counter reaches 2..5, which is the cap and still allowed.
    for ($i = 2; $i <= 5; $i++) {
        $test->get('/shop')->assertRedirectContains('/waiting-room');
    }

    // Arrival 6: client counter 6 > 5.
    return $test->get('/shop');
}

it('gives one browser five new tickets an hour and refuses the sixth with Retry-After and a page that names the wait', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = waitingRoomSpendOneBrowser($this);

    $response->assertStatus(429);

    $retryAfter = (int) $response->headers->get('Retry-After');
    expect($retryAfter)->toBeGreaterThan(0)
        ->and($retryAfter)->toBeLessThanOrEqual(3600);

    // The header and the page say the same thing, and the page says it in
    // words: a fresh hourly window is 3600s, which reads as 60 minutes.
    $response->assertSee('for this browser')
        ->assertSee('Please try again in about 60 minutes.')
        ->assertSee('429');
});

it('still queues a second browser on the same network after the first browser is refused', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    waitingRoomSpendOneBrowser($this)->assertStatus(429);

    // A second browser behind the same NAT: no cookie, so it is charged to
    // the network (IP counter 2 <= 200) and gets its own client counter 1.
    // The test client's `withCookie()` persists, so drop it to stand in
    // for a different browser.
    $this->defaultCookies = [];

    $this->get('/shop')->assertRedirectContains('/waiting-room');
});

it('refuses cookie-less arrivals from one network past the IP ceiling', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.ip_cap' => 3]);

    // Three cookie-less arrivals: IP counter 1..3, the ceiling, allowed.
    for ($i = 0; $i < 3; $i++) {
        $this->get('/shop')->assertRedirectContains('/waiting-room');
    }

    // The fourth: IP counter 4 > 3.
    Log::spy();
    $response = $this->get('/shop');

    $response->assertStatus(429)->assertSee('for your network');
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600);

    // The refusal is logged by cap, and never with the address it counted,
    // hashed or not (the brand and route ride in from RequestContext).
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Waiting room refused a new ticket.'
            && array_keys($context) === ['cap', 'retry_after']
            && $context['cap'] === 'ip')
        ->once();
});

it('charges the network only for the request that arrives without the browser cookie within the hour', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.ip_cap' => 1]);

    // No cookie: IP counter 1 (the ceiling), client counter 1.
    $first = $this->get('/shop');
    $first->assertRedirectContains('/waiting-room');
    $clientCookie = waitingRoomClientCookie($first);

    // With the cookie: the IP counter is not touched and stays at 1, the
    // client counter goes 2..5 — all allowed although the ceiling is 1.
    $this->withCookie(ClientCookie::NAME, $clientCookie);

    for ($i = 2; $i <= 5; $i++) {
        $this->get('/shop')->assertRedirectContains('/waiting-room');
    }

    // Another cookie-less arrival: IP counter 2 > 1.
    $this->defaultCookies = [];

    $this->get('/shop')->assertStatus(429)->assertSee('for your network');
});

it('falls back to the default caps when they are configured as zero', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.client_cap' => 0, 'commerce.waiting_room.ip_cap' => 0]);

    // A zero cap would refuse the very first arrival; the defaults (5 per
    // browser, 200 per network) give the same five-then-refuse sequence as
    // the unconfigured case.
    waitingRoomSpendOneBrowser($this)
        ->assertStatus(429)
        ->assertSee('for this browser');
});

it('treats a forged or foreign browser cookie as none and charges the network', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.ip_cap' => 1]);

    // No cookie: IP counter 1, the ceiling.
    $this->get('/shop')->assertRedirectContains('/waiting-room');

    // A genuine ticket-cookie value under the wrong HMAC domain: it does
    // not parse as a client, so the request counts as cookie-less and is
    // charged to the network — IP counter 2 > 1.
    $response = $this->withCookie(ClientCookie::NAME, TicketCookie::issue((string) Str::ulid()))->get('/shop');

    $response->assertStatus(429)->assertSee('for your network');

    // The refusal aborts before the redirect that would carry the cookie.
    expect(waitingRoomClientCookie($response))->toBeNull();
});

it('charges the network for a remembered browser\'s first ticket of each hour, so a cookie minted ahead buys nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.ip_cap' => 2]);

    // Minted an hour ahead: IP counter 1, client counter 1.
    $clientCookie = waitingRoomClientCookie($this->get('/shop'));

    // Both windows lapse (3600 s from the first charge).
    $this->travel(3601)->seconds();

    // Two cookie-less arrivals fill the fresh network window: IP 1, 2.
    $this->get('/shop')->assertRedirectContains('/waiting-room');
    $this->get('/shop')->assertRedirectContains('/waiting-room');

    // The old cookie opens a new client window, and that first ticket is
    // charged to the network: IP 3 > 2. Refused, and the browser window
    // stays unopened — so the second try is charged (IP 4 > 2) and
    // refused too, instead of slipping through as the window's second
    // ticket.
    $this->withCookie(ClientCookie::NAME, $clientCookie);

    $this->get('/shop')->assertStatus(429)->assertSee('for your network');
    $this->get('/shop')->assertStatus(429)->assertSee('for your network');
});

it('treats a browser cookie signed for another brand as none', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.ip_cap' => 1]);

    // IP counter 1, the ceiling.
    $this->get('/shop')->assertRedirectContains('/waiting-room');

    // A valid `wr_client` — for a different brand id. The HMAC binds the
    // brand, so here it parses as no cookie and is charged to the
    // network: IP 2 > 1.
    $foreign = ClientCookie::issue((string) Str::ulid(), (string) Str::ulid());

    expect(ClientCookie::parse($brand->getKey(), $foreign))->toBeNull();

    $this->withCookie(ClientCookie::NAME, $foreign)->get('/shop')
        ->assertStatus(429)
        ->assertSee('for your network');
});

it('issues the browser cookie once and leaves it alone on later visits', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $first = $this->get('/shop');
    $clientCookie = waitingRoomClientCookie($first);

    expect(ClientCookie::parse($brand->getKey(), $clientCookie))->toBeString()->toHaveLength(26);

    $second = $this->withCookie(ClientCookie::NAME, $clientCookie)->get('/shop');

    $second->assertRedirectContains('/waiting-room');
    expect($second->getCookie(ClientCookie::NAME))->toBeNull();
});

it('hands no browser cookie to a visitor whose existing ticket is reused', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $ticketCookie = waitingRoomCookieValue($this->get('/shop'), $brand);

    // Case 1 (the ticket cookie names a queued ticket) with no `wr_client`:
    // no counter is charged, so no browser cookie may be handed out —
    // otherwise repeating this request mints uncharged cookies without end.
    $response = $this->withCookie(TicketCookie::name($brand->getKey()), $ticketCookie)->get('/shop');

    $response->assertRedirectContains('/waiting-room');
    expect(waitingRoomClientCookie($response))->toBeNull();
});

it('mints a browser cookie only for a new arrival the network ceiling let through', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.ip_cap' => 1]);

    // First cookie-less arrival: IP 1 (the ceiling), gets a client; with it,
    // client 1..5 are its five tickets and the sixth is refused for the
    // browser (client 6 > 5) — the IP counter is never touched again.
    waitingRoomSpendOneBrowser($this)->assertStatus(429)->assertSee('for this browser');

    // Second cookie-less arrival: IP 2 > 1, refused for the network, and
    // it gets no cookie because the client id is minted only after the
    // ceiling has let a request through.
    $this->defaultCookies = [];
    $refused = $this->get('/shop');

    $refused->assertStatus(429)->assertSee('for your network');
    expect(waitingRoomClientCookie($refused))->toBeNull();

    // Case 2: a signed-in account whose remembered ticket is still queued,
    // arriving with no cookies at all, reuses it — uncharged, so no cookie.
    $user = User::factory()->create();
    app(WaitingRoomStore::class)->enqueue($brand->getKey(), (string) Str::ulid(), 'http://localhost/shop', (string) $user->getKey());

    $reused = $this->actingAs($user)->get('/shop');

    $reused->assertRedirectContains('/waiting-room');
    expect(waitingRoomClientCookie($reused))->toBeNull();
});

it('ignores a spoofed X-Forwarded-For when the proxy list comes from config as a comma string', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    // The production shape: `TRUSTED_PROXIES` as a comma-separated string
    // in `trustedproxy.proxies`, read by the middleware on each request.
    // 127.0.0.1 is in neither entry, so the header is ignored and all
    // three share the counter for 127.0.0.1: 1, 2, then 3 > 2.
    config([
        'trustedproxy.proxies' => '10.99.99.99,192.0.2.0/24',
        'commerce.waiting_room.ip_cap' => 2,
    ]);

    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.1'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.2'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.3'])->assertStatus(429)->assertSee('for your network');
});

it('counts the real remote address, not a spoofed X-Forwarded-For, when the sender is no trusted proxy', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    TrustProxies::at('10.99.99.99');
    config(['commerce.waiting_room.ip_cap' => 2]);

    // The test client connects from 127.0.0.1, which is not 10.99.99.99, so
    // `X-Forwarded-For` is ignored and `$request->ip()` is 127.0.0.1 for all
    // three: one shared counter, 1, 2, then 3 > 2.
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.1'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.2'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.3'])->assertStatus(429)->assertSee('for your network');
});

it('believes X-Forwarded-For from a trusted proxy, one counter per forwarded address', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    TrustProxies::at('127.0.0.1');
    config(['commerce.waiting_room.ip_cap' => 2]);

    // 127.0.0.1 is trusted, so each forwarded address is the client's own
    // and has its own counter: 1, 1, 1 — all under the ceiling of 2.
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.1'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.2'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.3'])->assertRedirectContains('/waiting-room');
});

it('counts an IPv6 network as its /64, so the addresses of one line share the ceiling (#367)', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    TrustProxies::at('127.0.0.1');
    config(['commerce.waiting_room.ip_cap' => 2]);

    // Three different addresses of 2001:db8:1:2::/64 are one network: 1, 2,
    // then 3 > 2 — where per address each would have a counter of its own.
    $this->get('/shop', ['X-Forwarded-For' => '2001:db8:1:2::1'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '2001:db8:1:2:aaaa:bbbb:cccc:dddd'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '2001:db8:1:2:ffff:ffff:ffff:ffff'])->assertStatus(429)->assertSee('for your network');

    // The next /64 is another network with a counter of its own.
    $this->get('/shop', ['X-Forwarded-For' => '2001:db8:1:3::1'])->assertRedirectContains('/waiting-room');
});

it('counts an IPv4-mapped IPv6 address as the IPv4 address it wraps (#367)', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    TrustProxies::at('127.0.0.1');
    config(['commerce.waiting_room.ip_cap' => 1]);

    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.9'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '::ffff:198.51.100.9'])->assertStatus(429)->assertSee('for your network');

    // Its neighbour in the same /24 is a network of its own: IPv4 is
    // counted per address, as before.
    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.10'])->assertRedirectContains('/waiting-room');
});

it('keeps the network counter under a keyed hash, never under a bare SHA-256 of the address (#367)', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    TrustProxies::at('127.0.0.1');

    $this->get('/shop', ['X-Forwarded-For' => '198.51.100.9'])->assertRedirectContains('/waiting-room');
    $this->get('/shop', ['X-Forwarded-For' => '2001:db8:1:2::1'])->assertRedirectContains('/waiting-room');

    // The test store keeps its counters in an array; read the keys it was
    // asked to count under.
    $counters = (fn (): array => $this->ipAttempts)->call(app(WaitingRoomStore::class));
    $brandId = $brand->getKey();

    expect(array_keys($counters[$brandId]))->toEqualCanonicalizing([
        hash_hmac('sha256', "network:{$brandId}:198.51.100.9", (string) config('app.key')),
        hash_hmac('sha256', "network:{$brandId}:20010db800010002/64", (string) config('app.key')),
    ])->and(array_keys($counters[$brandId]))->not->toContain(hash('sha256', '198.51.100.9'))
        ->and(array_keys($counters[$brandId]))->toContain(NetworkKey::of($brandId, '198.51.100.9'));
});

it('counts a browser only inside a running window, and opens none by itself (#367)', function (): void {
    $brand = $this->withBrand();
    $store = app(WaitingRoomStore::class);
    $clientId = (string) Str::ulid();

    // No window: 0, and nothing opened — the next plain count is the first.
    expect($store->incrementOpenClientAttempts($brand->getKey(), $clientId))->toBe(0)
        ->and($store->incrementClientAttempts($brand->getKey(), $clientId))->toBe(1)
        ->and($store->incrementOpenClientAttempts($brand->getKey(), $clientId))->toBe(2);

    // The window lapses: 0 again, and again nothing is opened.
    $this->travel(3601)->seconds();

    expect($store->incrementOpenClientAttempts($brand->getKey(), $clientId))->toBe(0)
        ->and($store->incrementClientAttempts($brand->getKey(), $clientId))->toBe(1);
});

it('reads the seconds left in the per-IP window from the store', function (): void {
    $brand = $this->withBrand();
    $store = app(WaitingRoomStore::class);
    $ipHash = hash('sha256', '203.0.113.7');

    // Nothing counted yet: the honest answer is the whole window, so a
    // refusal can always put a usable number in `Retry-After`.
    expect($store->ipWindowResetsIn($brand->getKey(), $ipHash))->toBe(3600);

    $store->incrementIpAttempts($brand->getKey(), $ipHash);

    expect($store->ipWindowResetsIn($brand->getKey(), $ipHash))->toBeGreaterThan(0)
        ->and($store->ipWindowResetsIn($brand->getKey(), $ipHash))->toBeLessThanOrEqual(3600);
});

it('reads the seconds left in a browser\'s window from the store', function (): void {
    $brand = $this->withBrand();
    $store = app(WaitingRoomStore::class);
    $clientId = (string) Str::ulid();

    // Nothing counted yet: the whole window, as for the network counter.
    expect($store->clientWindowResetsIn($brand->getKey(), $clientId))->toBe(3600);

    $store->incrementClientAttempts($brand->getKey(), $clientId);

    expect($store->clientWindowResetsIn($brand->getKey(), $clientId))->toBeGreaterThan(0)
        ->and($store->clientWindowResetsIn($brand->getKey(), $clientId))->toBeLessThanOrEqual(3600);
});

it('lets an operator holding commerce.manage-products on this brand bypass the queue', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $operator = waitingRoomBrandOperator($brand);

    $this->actingAs($operator)->get('/shop')->assertOk();
});

it('declares the ticket and browser cookies', function (): void {
    $declared = collect(app(CookieRegistry::class)->all())->pluck('name');

    expect($declared->contains('waiting_room_*'))->toBeTrue()
        ->and($declared->contains('wr_client'))->toBeTrue();
});

it('saves the waiting room settings for a brand', function (): void {
    [, $admin] = waitingRoomConsoleOperator();
    $brand = Brand::factory()->create(['slug' => 'wr-settings']);

    $this->actingAs($admin)
        ->put("http://admin.waiting-room.test/admin/brands/{$brand->getKey()}/waiting-room", [
            'admitPerInterval' => 100,
            'admissionTtlMinutes' => 15,
        ])
        ->assertRedirect();

    $settings = WaitingRoomSettings::forBrand($brand->getKey());
    expect($settings->admit_per_interval)->toBe(100)
        ->and($settings->admission_ttl_minutes)->toBe(15);
});

it('validates the waiting room settings bounds', function (): void {
    [, $admin] = waitingRoomConsoleOperator();
    $brand = Brand::factory()->create(['slug' => 'wr-invalid']);

    $this->actingAs($admin)
        ->put("http://admin.waiting-room.test/admin/brands/{$brand->getKey()}/waiting-room", [
            'admitPerInterval' => 0,
            'admissionTtlMinutes' => 500,
        ])
        ->assertSessionHasErrors(['admitPerInterval', 'admissionTtlMinutes']);
});

it('requires commerce.manage-waiting-room to save waiting room settings', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.waiting-room-perm.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    foreach (['platform.access-admin', 'platform.view-brands'] as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    $role = Role::query()->create(['name' => 'Viewer', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'platform.view-brands']);
    $viewer = User::factory()->create();
    $viewer->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    $brand = Brand::factory()->create(['slug' => 'wr-perm']);

    $this->actingAs($viewer)
        ->put("http://admin.waiting-room-perm.test/admin/brands/{$brand->getKey()}/waiting-room", [
            'admitPerInterval' => 100,
            'admissionTtlMinutes' => 15,
        ])
        ->assertForbidden();
});

it('shows the waiting room settings card on the brand edit page only while the feature is active', function (): void {
    [, $admin] = waitingRoomConsoleOperator();
    $brand = Brand::factory()->create(['slug' => 'wr-edit-page']);
    $this->withBrand($brand);
    WaitingRoomSettings::factory()->create(['admit_per_interval' => 77, 'admission_ttl_minutes' => 12]);

    $this->actingAs($admin)
        ->get("http://admin.waiting-room.test/admin/brands/{$brand->getKey()}/edit")
        ->assertInertia(function (AssertableInertia $page): void {
            $feature = collect($page->toArray()['props']['features'])->firstWhere('name', 'commerce:waiting-room');

            expect($feature['settingsComponent'])->toBeNull();
        });

    $this->activateFeature('commerce:waiting-room', $brand);

    $this->actingAs($admin)
        ->get("http://admin.waiting-room.test/admin/brands/{$brand->getKey()}/edit")
        ->assertInertia(function (AssertableInertia $page): void {
            $feature = collect($page->toArray()['props']['features'])->firstWhere('name', 'commerce:waiting-room');

            expect($feature['settingsComponent'])->toBe('commerce/admin/WaitingRoomSettingsCard')
                ->and($feature['settingsProps']['settings']['admitPerInterval'])->toBe(77)
                ->and($feature['settingsProps']['settings']['admissionTtlMinutes'])->toBe(12);
        });
});

/*
|--------------------------------------------------------------------------
| The holding page, the admission tick, and its heartbeat (Task 13)
|--------------------------------------------------------------------------
*/

it('answers the status endpoint for a queued ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = $this->get('/shop');
    $cookieValue = waitingRoomCookieValue($response, $brand);

    $status = $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/waiting-room/status');

    $status->assertOk()->assertJson([
        'position' => 1,
        'admitted' => false,
        'redirectTo' => null,
        'depth' => 1,
    ]);
});

it('answers the status endpoint for an admitted ticket with its intended redirect', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = $this->get('/shop');
    $cookieValue = waitingRoomCookieValue($response, $brand);

    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    $status = $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/waiting-room/status');

    $status->assertOk();
    expect($status->json('admitted'))->toBeTrue()
        ->and($status->json('redirectTo'))->toBe('http://localhost/shop')
        ->and($status->json('position'))->toBeNull();
});

it('sends a visitor without a waiting room ticket back to the shop', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $this->get('/waiting-room')->assertRedirect(route('commerce.shop.index'));
});

it('renders the waiting room page with the ticket position', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = $this->get('/shop');
    $cookieValue = waitingRoomCookieValue($response, $brand);

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/waiting-room')
        ->assertInertia(function (AssertableInertia $page): void {
            $page->component('waiting-room/Show')
                ->where('position', 1)
                ->where('depth', 1)
                ->has('admitPerInterval')
                ->where('intervalSeconds', 5);
        });
});

it('sends an already-admitted visitor who revisits the waiting room page straight on', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = $this->get('/shop');
    $cookieValue = waitingRoomCookieValue($response, $brand);

    app(AdmitFromWaitingRoom::class)->handle($brand, 1);

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/waiting-room')
        ->assertRedirect('http://localhost/shop');
});

it('sends a visitor whose ticket the store has forgotten back to the shop to re-queue', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $response = $this->get('/shop');
    $cookieValue = waitingRoomCookieValue($response, $brand);
    $ticketId = TicketCookie::parse($cookieValue);

    // The cookie still parses to a signed, well-formed ticket id — the
    // store just no longer recognizes it (its TTL lapsed). A12: this must
    // never render "number 0"; the gate re-issues a ticket from `/shop`.
    app(WaitingRoomStore::class)->forget($brand->getKey(), $ticketId);

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookieValue)
        ->get('/waiting-room')
        ->assertRedirect(route('commerce.shop.index'));
});

it('dispatches twelve staggered admission batches only for a brand with a busy queue', function (): void {
    Queue::fake();

    $busyBrand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $busyBrand);
    app(WaitingRoomStore::class)->enqueue($busyBrand->getKey(), (string) Str::ulid(), 'https://example.test/shop', null);

    $quietBrand = Brand::factory()->withDomain('quiet.waiting-room.test')->create();
    $this->activateFeature('commerce:waiting-room', $quietBrand);

    $offBrand = Brand::factory()->withDomain('off.waiting-room.test')->create();
    app(WaitingRoomStore::class)->enqueue($offBrand->getKey(), (string) Str::ulid(), 'https://example.test/shop', null);

    $this->artisan('commerce:waiting-room-tick')->assertExitCode(0);

    Queue::assertPushed(AdmitWaitingRoomBatch::class, 12);

    Queue::assertPushed(AdmitWaitingRoomBatch::class, fn (AdmitWaitingRoomBatch $job): bool => $job->brandId === $busyBrand->getKey());

    // Twelve genuinely distinct dispatches, not one collapsed by the
    // unique lock — see AdmitWaitingRoomBatch::uniqueId()'s docblock.
    $distinctDelays = Queue::pushed(AdmitWaitingRoomBatch::class)
        ->map(fn (AdmitWaitingRoomBatch $job) => $job->delay?->getTimestamp())
        ->unique();
    expect($distinctDelays)->toHaveCount(12);
});

it('admits from the queue and records the admission run when the batch job executes', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    WaitingRoomSettings::factory()->create(['admit_per_interval' => 1]);

    $response = $this->get('/shop');
    $ticketId = TicketCookie::parse(waitingRoomCookieValue($response, $brand));

    $store = app(WaitingRoomStore::class);
    expect($store->lastAdmissionAt($brand->getKey()))->toBeNull();

    // Run synchronously — QUEUE_CONNECTION=sync would already do this for
    // a real dispatch, but calling handle() directly keeps this test from
    // depending on that environment default.
    app()->call([new AdmitWaitingRoomBatch($brand->getKey()), 'handle']);

    expect($store->isAdmitted($brand->getKey(), $ticketId))->toBeTrue()
        ->and($store->lastAdmissionAt($brand->getKey()))->not->toBeNull();
});

it('leaves no trace and admits nobody when the brand never switched the feature on', function (): void {
    $brand = $this->withBrand();
    $store = app(WaitingRoomStore::class);
    $store->enqueue($brand->getKey(), (string) Str::ulid(), 'https://example.test/shop', null);

    app()->call([new AdmitWaitingRoomBatch($brand->getKey()), 'handle']);

    expect($store->lastAdmissionAt($brand->getKey()))->toBeNull()
        ->and($store->depth($brand->getKey()))->toBe(1);
});

it('fails the waiting room health check when a busy brand has no recent admission, and passes once one runs', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    $store = app(WaitingRoomStore::class);
    $store->enqueue($brand->getKey(), (string) Str::ulid(), 'https://example.test/shop', null);

    $check = app(WaitingRoomCheck::class);

    expect((string) $check->run()->status)->toBe('failed');

    $store->recordAdmissionRun($brand->getKey());
    expect((string) $check->run()->status)->toBe('ok');

    Carbon::setTestNow(now()->addMinutes(3));
    expect((string) $check->run()->status)->toBe('failed');
    Carbon::setTestNow();
});

it('passes the waiting room health check when nobody is queued at all', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    expect((string) app(WaitingRoomCheck::class)->run()->status)->toBe('ok');
});
