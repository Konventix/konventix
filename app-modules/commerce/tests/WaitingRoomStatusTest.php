<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Konventix\Commerce\WaitingRoom\ArrayWaitingRoomStore;
use Konventix\Commerce\WaitingRoom\TicketCookie;
use Konventix\Commerce\WaitingRoom\WaitingRoomSnapshot;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Platform\Models\Brand;

/**
 * The lean status poll (0.24.2 A1): no session, no CSRF, no Inertia, no
 * locale/appearance, no-store, one store round trip. Helpers prefixed
 * `statusLean*` (Pest helpers are process-global).
 */
function statusLeanQueue(Brand $brand, string $url = 'http://localhost/shop'): string
{
    $ticketId = (string) Str::ulid();
    app(WaitingRoomStore::class)->enqueue($brand->getKey(), $ticketId, $url, null);

    return TicketCookie::issue($ticketId);
}

it('answers a queued ticket with the unchanged JSON shape', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $cookie = statusLeanQueue($brand);

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookie)
        ->get('/waiting-room/status')
        ->assertOk()
        ->assertExactJson(['position' => 1, 'admitted' => false, 'redirectTo' => null, 'depth' => 1]);
});

it('answers an admitted ticket with its intended url', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $cookie = statusLeanQueue($brand, 'http://localhost/cart');
    $store = app(WaitingRoomStore::class);
    $ticketId = $store->admitNext($brand->getKey(), 1)[0];
    $store->markAdmitted($brand->getKey(), $ticketId, CarbonImmutable::now(), CarbonImmutable::now()->addMinutes(30));

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookie)
        ->get('/waiting-room/status')
        ->assertOk()
        ->assertExactJson(['position' => null, 'admitted' => true, 'redirectTo' => 'http://localhost/cart', 'depth' => 0]);
});

it('answers a signed but unknown ticket and a missing cookie with position null and the depth', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    statusLeanQueue($brand);

    $unknown = TicketCookie::issue((string) Str::ulid());

    $this->withCookie(TicketCookie::name($brand->getKey()), $unknown)
        ->get('/waiting-room/status')
        ->assertOk()
        ->assertExactJson(['position' => null, 'admitted' => false, 'redirectTo' => null, 'depth' => 1]);

    $this->get('/waiting-room/status')
        ->assertOk()
        ->assertExactJson(['position' => null, 'admitted' => false, 'redirectTo' => null, 'depth' => 1]);
});

it('sets no cookie, starts no session and marks the answer no-store', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $cookie = statusLeanQueue($brand);

    $response = $this->withCookie(TicketCookie::name($brand->getKey()), $cookie)->get('/waiting-room/status');

    expect($response->headers->getCookies())->toBeEmpty()
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    $middleware = Route::getRoutes()->getByName('commerce.waiting-room.status')->gatherMiddleware();
    expect($middleware)->not->toContain(StartSession::class)
        ->and(implode(',', array_map('strval', $middleware)))->not->toContain('HandleInertiaRequests');
});

it('reads the store exactly once per poll', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);

    // ArrayWaitingRoomStore is final, so a strict interface mock stands in:
    // any call other than one snapshot() read fails as an unexpected call.
    $ticketId = (string) Str::ulid();
    $store = Mockery::mock(WaitingRoomStore::class);
    $store->shouldReceive('snapshot')
        ->once()
        ->with($brand->getKey(), $ticketId)
        ->andReturn(new WaitingRoomSnapshot(position: 1, admitted: false, intendedUrl: null, depth: 1));
    $this->instance(WaitingRoomStore::class, $store);
    $cookie = TicketCookie::issue($ticketId);

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookie)
        ->get('/waiting-room/status')
        ->assertOk()
        ->assertJsonPath('position', 1);
});

it('touches neither the user, the session nor the page tables', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    $cookie = statusLeanQueue($brand);

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    $this->withCookie(TicketCookie::name($brand->getKey()), $cookie)->get('/waiting-room/status')->assertOk();

    foreach (['"sessions"', '"users"', '"policies"', '"policy_versions"', '"media_items"', '"carts"', '"menu_items"'] as $table) {
        expect(array_filter($statements, fn (string $sql): bool => str_contains($sql, $table)))->toBeEmpty();
    }
});

it('404s when the brand never switched the waiting room on', function (): void {
    $this->withBrand();

    $this->get('/waiting-room/status')->assertNotFound();
});

it('builds the array snapshot like the individual reads', function (): void {
    $store = new ArrayWaitingRoomStore;
    $store->enqueue('b1', 't1', 'http://x/shop', null);
    $store->enqueue('b1', 't2', 'http://x/cart', null);

    expect($store->snapshot('b1', 't2'))->toEqual(new WaitingRoomSnapshot(position: 2, admitted: false, intendedUrl: 'http://x/cart', depth: 2))
        ->and($store->snapshot('b1', null))->toEqual(new WaitingRoomSnapshot(position: null, admitted: false, intendedUrl: null, depth: 2));
});
