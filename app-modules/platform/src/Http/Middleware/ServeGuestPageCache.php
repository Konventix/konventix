<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\GuestPageCache;
use Konventix\Platform\WaitingRoom\WaitingRoomGate;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Serves anonymous GETs of opted-in public pages from a short-lived cache
 * (spec 0.24.0 §4b). Opt in per route with the alias `guest-page-cache`.
 * Its parameters: a number is the TTL in seconds (default
 * `platform.page_cache.ttl`), anything else names a query parameter the
 * route reads — `guest-page-cache:page` on a paginated index,
 * `guest-page-cache:120,page` for both. Any query the route does not allow
 * bypasses the cache.
 *
 * Whatever rendered the page may shorten the TTL for this answer
 * (`GuestPageCache::limitTtl()`, a block that flips at a sale opening): the
 * entry is then fresh for the shorter of the two.
 *
 * An entry past its TTL is refilled by one request while the others are
 * served the stale page (`X-Page-Cache: stale`, see GuestPageCache), so an
 * expiry under load is one render, not one per waiting guest. A refill
 * that fails with a 5xx keeps the stale entry and serves it in place of the
 * error (stale-if-error).
 *
 * Where it runs is the whole design (bootstrap/app.php): after ResolveBrand,
 * which the `web` group prepends and which names the brand's session cookie,
 * and ahead of EncryptCookies, AddQueuedCookiesToResponse and StartSession
 * in the priority list. A hit therefore starts no session, authenticates
 * nobody, shares no Inertia props and runs no controller; a miss sees every
 * cookie the stack below adds, so it can take them all off again.
 *
 * It never reads or writes for a request that carries a session cookie by
 * any name it can have (#764: under Octane the session Store is built at
 * worker boot with the default name, so the browser never carries the
 * brand-scoped one, {@see sessionCookieNames()}) or a `remember_*` cookie: a
 * signed-in member, or a guest with a
 * session (a cart, a flash message, a half-filled form), always gets their
 * own page. A stored page has no cookies, and a guest served one gets none
 * either — the client's session primer (`resources/js/lib/sessionPrimer.ts`)
 * fetches a session before its first write, so a footer dialog posted from a
 * cached page does not answer 419.
 *
 * `scope=shop` adds that BrandCache scope's version to the page key, for a
 * page built from a scope's cached data.
 * `door` marks a route behind `ensure-waiting-room`: the cache then works
 * only while the gate would admit anyone.
 *
 * The global SecurityHeaders and AssignCorrelationId wrap this middleware,
 * so a hit still leaves with this request's CSP header and `X-Request-ID`;
 * the body gets the same nonce and id through the placeholders.
 */
final class ServeGuestPageCache
{
    public function __construct(
        private readonly GuestPageCache $pages,
        private readonly BrandContext $brands,
    ) {}

    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        $seconds = null;
        $allowedQuery = [];
        $behindDoor = false;
        $scope = null;

        foreach ($parameters as $parameter) {
            if ($parameter === 'door') {
                $behindDoor = true;
            } elseif (str_starts_with($parameter, 'scope=')) {
                $scope = substr($parameter, 6);
            } elseif (ctype_digit($parameter)) {
                $seconds = (int) $parameter;
            } elseif ($parameter !== '') {
                $allowedQuery[] = $parameter;
            }
        }

        $key = $this->keyFor($request, $allowedQuery, $behindDoor, $scope);

        if ($key === null) {
            return $next($request);
        }

        $nonce = (string) Vite::cspNonce();
        $correlationId = (string) $request->headers->get('X-Request-ID', '');
        $entry = $this->pages->get($key);

        if ($entry !== null && $this->pages->isFresh($entry)) {
            return $this->serve($entry, $nonce, $correlationId, 'hit');
        }

        // Stale: one request refills, everyone else keeps getting the old
        // page until it has. HEAD cannot refill (below), so it never asks.
        $lock = null;

        if ($entry !== null) {
            $lock = $request->isMethod('GET') ? $this->pages->fillLock($key) : null;

            if ($lock === null || ! $this->pages->acquire($lock)) {
                return $this->serve($entry, $nonce, $correlationId, 'stale');
            }
        }

        try {
            return $this->render($request, $next, $key, $nonce, $correlationId, $seconds, $lock !== null ? $entry : null);
        } finally {
            if ($lock !== null) {
                $this->pages->releaseLock($lock);
            }
        }
    }

    /**
     * @param  array{status: int, headers: array<string, list<string|null>>, body: string, nonce: string, correlation: string, freshUntil: int}  $entry
     */
    private function serve(array $entry, string $nonce, string $correlationId, string $outcome): Response
    {
        $response = $this->pages->restore($entry, $nonce, $correlationId);
        $response->headers->set(GuestPageCache::HEADER, $outcome);

        return $response;
    }

    /**
     * Renders the page and stores it when it may be stored. A refill whose
     * answer may no longer be stored (an opt-out, a 404 now) drops the stale
     * entry rather than leaving it to be served for the rest of its grace.
     * A refill that failed (a 5xx) says nothing about the page: the stale
     * entry stays and is served instead of the error (stale-if-error), and
     * the next request past the lock tries again. The route pipeline has
     * already turned a thrown exception into its 500 response by the time
     * `$next` returns, so a throwing controller lands here too.
     *
     * @param  array{status: int, headers: array<string, list<string|null>>, body: string, nonce: string, correlation: string, freshUntil: int}|null  $stale  the entry this request refills
     */
    private function render(Request $request, Closure $next, string $key, string $nonce, string $correlationId, ?int $seconds, ?array $stale): Response
    {
        $response = $next($request);

        if ($stale !== null && $response->isServerError()) {
            return $this->serve($stale, $nonce, $correlationId, 'stale');
        }

        // HEAD may read a stored GET, never fill one: the router has already
        // emptied a HEAD response's body by the time it gets back here.
        if ($request->isMethod('GET') && $this->isStorable($request, $response) && ! $this->refusesAsAuthenticated($request, $response) && $nonce !== '' && $correlationId !== '') {
            foreach ($response->headers->getCookies() as $cookie) {
                $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }

            // A block on the page may go stale before the route's TTL is over
            // (a sale opening): the shorter of the two wins.
            $ttl = $seconds ?? (int) config('platform.page_cache.ttl', 60);
            $ttl = min($ttl, GuestPageCache::ttlLimit($request) ?? $ttl);
            $this->pages->put($key, $response, $nonce, $correlationId, max(1, $ttl));
            $response->headers->set(GuestPageCache::HEADER, 'miss');
        } elseif ($stale !== null) {
            $this->pages->forget($key);
        }

        return $response;
    }

    /**
     * The key when this request may use the cache, null when it must not.
     *
     * @param  list<string>  $allowedQuery
     */
    private function keyFor(Request $request, array $allowedQuery, bool $behindDoor, ?string $scope): ?string
    {
        if (! (bool) config('platform.page_cache.enabled', true) || ! $request->isMethodCacheable()) {
            return null;
        }

        // The admin host resolves no brand and is never cached.
        $brand = $this->brands->current();

        if ($brand === null) {
            return null;
        }

        if ($behindDoor && ! $this->doorIsOpen($request)) {
            return null;
        }

        // Every name the session cookie can carry (#764).
        foreach ($this->sessionCookieNames() as $name) {
            if ($request->cookies->has($name)) {
                return null;
            }
        }

        foreach (array_keys($request->cookies->all()) as $name) {
            if (str_starts_with((string) $name, 'remember_')) {
                return null;
            }
        }

        // A user already on the guard before the session started (a token
        // guard, a test's actingAs()) is not a guest either. `hasUser()`
        // only looks; it never reads a session.
        if (Auth::guard()->hasUser()) {
            return null;
        }

        return $this->pages->key($request, (string) $brand->getKey(), $allowedQuery, $scope);
    }

    /**
     * The names a session cookie can arrive under: the one the Store was
     * built with (under Octane the default name, fixed at worker boot, and the
     * only one a browser ever holds), the configured name (the brand-scoped
     * one once ResolveBrand ran) and the app's default name.
     *
     * @return list<string>
     */
    private function sessionCookieNames(): array
    {
        return array_values(array_unique(array_filter([
            app('session')->driver()->getName(),
            (string) config('session.cookie'),
            Str::slug((string) config('app.name', 'konventix')).'-session',
        ], fn (string $name): bool => $name !== '')));
    }

    /**
     * Defence in depth on write (#764): a page rendered for somebody signed
     * in is never stored, whatever let the request in. Checked after `$next`,
     * when StartSession and the guard have run, and on the page itself: the
     * shared `auth.user` prop of an Inertia page (a full load embeds it in the
     * HTML, a visit answers it as JSON; both write `"auth":{"user":` in front
     * of the value, the HTML with its quotes escaped).
     */
    private function refusesAsAuthenticated(Request $request, Response $response): bool
    {
        $authenticated = Auth::guard()->hasUser()
            || preg_match('/(?:"|&quot;)auth(?:"|&quot;):\{(?:"|&quot;)user(?:"|&quot;):(?!null)/', (string) $response->getContent()) === 1;

        if ($authenticated) {
            // No user data: the path and the brand are enough to find the page.
            Log::warning('page_cache.refused_authenticated', [
                'path' => $request->path(),
                'brand_id' => $this->brands->current()?->getKey(),
            ]);
        }

        return $authenticated;
    }

    /**
     * A hit runs no route middleware, so the gate is asked here. No gate
     * bound means `ensure-waiting-room` passes everything through as well.
     */
    private function doorIsOpen(Request $request): bool
    {
        return ! app()->bound(WaitingRoomGate::class)
            || app(WaitingRoomGate::class)->admitsEveryone($request);
    }

    /**
     * Only a complete 200 that its controller did not opt out of the cache
     * ({@see GuestPageCache::doNotCache()}) and that nobody marked `private`
     * or `no-store` themselves. Symfony computes `no-cache, private` for a
     * response that set no cache header at all, and appends `private` to one
     * that set anything without `public` — so the computed value says nothing
     * about anybody's decision; the directives somebody actually set do.
     */
    private function isStorable(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() !== 200 || $response->getContent() === false || GuestPageCache::isOptedOut($request)) {
            return false;
        }

        $explicit = $this->explicitCacheControl($response->headers);

        return ! array_key_exists('no-store', $explicit) && ! array_key_exists('private', $explicit);
    }

    /**
     * The `Cache-Control` directives set on the response, before Symfony's
     * computed defaults: `ResponseHeaderBag` answers every public read with
     * the computed value and keeps the set ones in its parent's property.
     *
     * @return array<string, mixed>
     */
    private function explicitCacheControl(ResponseHeaderBag $headers): array
    {
        return (fn (): array => $this->cacheControl)->call($headers);
    }
}
