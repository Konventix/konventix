<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\GuestPageCache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Serves anonymous GETs of opted-in public pages from a short-lived cache
 * (spec 0.24.0 §4b). Opt in per route with the alias `guest-page-cache`
 * (`guest-page-cache:120` for a TTL other than `platform.page_cache.ttl`).
 *
 * Where it runs is the whole design (bootstrap/app.php): after ResolveBrand,
 * which the `web` group prepends and which names the brand's session cookie,
 * and ahead of EncryptCookies, AddQueuedCookiesToResponse and StartSession
 * in the priority list. A hit therefore starts no session, authenticates
 * nobody, shares no Inertia props and runs no controller; a miss sees every
 * cookie the stack below adds, so it can take them all off again.
 *
 * It never reads or writes for a request that carries this brand's session
 * cookie or a `remember_*` cookie: a signed-in member, or a guest with a
 * session (a cart, a flash message, a half-filled form), always gets their
 * own page. A stored page has no cookies, and a guest served one gets none
 * either — the client's session primer (`resources/js/lib/sessionPrimer.ts`)
 * fetches a session before its first write, so a footer dialog posted from a
 * cached page does not answer 419.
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

    public function handle(Request $request, Closure $next, ?string $seconds = null): Response
    {
        $key = $this->keyFor($request);

        if ($key === null) {
            return $next($request);
        }

        $nonce = (string) Vite::cspNonce();
        $correlationId = (string) $request->headers->get('X-Request-ID', '');

        if ($request->isMethodCacheable() && ($entry = $this->pages->get($key)) !== null) {
            $response = $this->pages->restore($entry, $nonce, $correlationId);
            $response->headers->set(GuestPageCache::HEADER, 'hit');

            return $response;
        }

        $response = $next($request);

        // HEAD may read a stored GET, never fill one: the router has already
        // emptied a HEAD response's body by the time it gets back here.
        if ($request->isMethod('GET') && $this->isStorable($request, $response) && $nonce !== '' && $correlationId !== '') {
            foreach ($response->headers->getCookies() as $cookie) {
                $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }

            $ttl = $seconds !== null && ctype_digit($seconds) ? (int) $seconds : (int) config('platform.page_cache.ttl', 60);
            $this->pages->put($key, $response, $nonce, $correlationId, max(1, $ttl));
            $response->headers->set(GuestPageCache::HEADER, 'miss');
        }

        return $response;
    }

    /**
     * The key when this request may use the cache, null when it must not.
     */
    private function keyFor(Request $request): ?string
    {
        if (! (bool) config('platform.page_cache.enabled', true) || ! $request->isMethodCacheable()) {
            return null;
        }

        // The admin host resolves no brand and is never cached.
        $brand = $this->brands->current();

        if ($brand === null) {
            return null;
        }

        // ResolveBrand has already set this request's cookie name
        // (`<app>_<brand slug>_session`).
        if ($request->cookies->has((string) config('session.cookie'))) {
            return null;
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

        return $this->pages->key($request, (string) $brand->getKey());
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
