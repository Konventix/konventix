<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware as InertiaMiddleware;
use Konventix\Platform\Cookies\CookiePreferences;
use Konventix\Platform\Environment\InstanceVersion;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * The guest page cache's store: key, fill and replay (spec 0.24.0 §4b).
 *
 * A stored page is a plain array — status, headers, body — on the
 * `cache.brand_store` store, the evictable instance, because every entry is
 * rebuildable and a hit is unserialized through the cache's class allowlist
 * (.ai/rules/config.md).
 *
 * Two values in a page belong to the request that rendered it and are
 * swapped for placeholders before storing: the CSP nonce (`SecurityHeaders`
 * mints one per request and puts it in the header; the body's `nonce="…"`
 * attributes and the `Link` preload header must carry the same one) and the
 * correlation id the shared Inertia props carry (`correlationId`, the
 * `X-Request-ID` that `AssignCorrelationId` writes onto the request). The
 * correlation id is replaced only inside its own JSON member, never as a
 * bare substring: a client may choose its own `X-Request-ID`, and a short
 * one matching ordinary page text must not rewrite that text for everyone.
 * Each entry mints its own random placeholders and stores them beside the
 * body: a fixed, public placeholder would let anyone who can put text on a
 * page (a news body, a profile) write `nonce="<placeholder>"` into it and
 * have every hit turn that into the request's valid nonce.
 *
 * The key is `page:{brand}:{brand version}:{release}:{asset version}:{hash}`.
 * The brand version moves on every brand bump (`BrandCache`, §4a) and on
 * `page-cache:clear`; the asset version is the one Inertia compares
 * (`X-Inertia-Version`), so a deploy starts from an empty cache.
 *
 * What may vary a page for a guest is the host, the path, the query
 * parameters its route allows (`guest-page-cache:page` on a paginated index;
 * none by default) and the three unencrypted preference cookies the shell
 * reads — each reduced
 * to what the shell renders from it, so the key space is a handful of
 * variants per page. Anything else a request can choose freely — other query
 * parameters, a preference cookie with a value the shell never writes,
 * Inertia partial reloads, an outdated asset version, an `Authorization`
 * header — makes the request uncacheable (`key()` answers null) instead of
 * becoming part of the key: an LRU instance shared with the brand data cache
 * must not hold one entry per random `?utm_…` or cookie value.
 *
 * A controller that knows its answer must not be shared calls
 * {@see doNotCache()} — a page with a guest form, a live page that polls
 * faster than the cache expires, a page past the last one
 * ({@see doNotCachePastTheLastPage()}). Whatever knows its answer goes stale
 * at a given moment calls {@see limitTtl()} instead: the page is stored, but
 * fresh no longer than that — `BlockCompositionRenderer` does it for a
 * composition holding a block that limits its freshness (`LimitsCacheTtl`, a
 * sale opening), so the guest TTL is the shorter of the route's and the
 * composition's.
 *
 * Expiry is stale-while-revalidate: an entry is fresh for its TTL and stays
 * in the store for as long again ({@see put()}). The first request after the
 * TTL that wins {@see fillLock()} renders and stores the page; every other
 * request meanwhile gets the stale entry instead of rendering it too. A
 * brand bump changes the key, so the first requests after one have no stale
 * entry to fall back on and render together — accepted: bumps follow an
 * operator's edit, not the clock.
 *
 * Fails open ({@see CacheOutage}): with the cache instance unreachable no
 * request gets a key, so every page renders as if the cache were off.
 */
final class GuestPageCache
{
    public const string HEADER = 'X-Page-Cache';

    /** The request attribute {@see doNotCache()} sets. */
    public const string OPT_OUT = 'konventix.guest_page_cache.opt_out';

    /** The request attribute {@see limitTtl()} lowers. */
    public const string TTL_LIMIT = 'konventix.guest_page_cache.ttl_limit';

    /** What every per-entry placeholder starts with (random tail, {@see put()}). */
    public const string PLACEHOLDER_PREFIX = '__KX_';

    /**
     * Query parameters a route may allow (`guest-page-cache:page`), with the
     * longest value accepted. A parameter the route does not allow, or a
     * longer page number, bypasses the cache: nobody pages past 999 of a news
     * index, and every digit more is ten times the entries one script can
     * make. A route allows none unless it says so, so `?page=` on a page that
     * does not paginate never becomes a thousand copies of it.
     */
    public const array QUERY_LIMITS = ['page' => 3];

    /** How long, beyond its TTL, a stale entry is kept to serve while one request refills it. */
    private const int GRACE_FACTOR = 1;

    /** How long one request may hold the right to refill an entry. */
    private const int FILL_LOCK_SECONDS = 10;

    /** The values `useAppearance` writes into the `appearance` cookie. */
    private const array APPEARANCES = ['light', 'dark', 'system'];

    /** The values the sidebar writes into `sidebar_state`. */
    private const array SIDEBAR_STATES = ['true', 'false'];

    /**
     * The asset version last computed from the build manifest, keyed by its
     * path, mtime and size. A static on purpose: it holds the hash of a
     * public build file, the same for every request, brand and visitor of
     * the worker, so it cannot carry one request's data into the next under
     * Octane; it holds one entry, and a rebuilt manifest changes the key.
     *
     * @var array{key: string, version: string}|null
     */
    private static ?array $manifestVersion = null;

    /**
     * Headers the outer middleware sets again on every response — the
     * global `AssignCorrelationId` and `SecurityHeaders` — plus the cookies
     * and the date. A stored `Content-Security-Policy-Report-Only` would
     * otherwise outlive the request whose nonce it names.
     *
     * @var list<string>
     */
    private const array UNSTORED_HEADERS = [
        'set-cookie',
        'date',
        'x-request-id',
        'content-security-policy',
        'content-security-policy-report-only',
        'reporting-endpoints',
        'strict-transport-security',
        'x-content-type-options',
        'referrer-policy',
        'x-frame-options',
        'permissions-policy',
        'x-page-cache',
    ];

    public function __construct(private readonly BrandCache $brands) {}

    /**
     * The cache key for this request, or null when the request may not use
     * the cache at all.
     */
    /**
     * @param  list<string>  $allowedQuery  the query parameters this route reads
     */
    public function key(Request $request, string $brandId, array $allowedQuery = [], ?string $scope = null): ?string
    {
        // `input()` reads a JSON body before the query string, so a GET with
        // one could choose the page its controller renders while the key
        // names another. No page a guest is served is asked for with a body.
        if ($request->headers->has('Authorization') || $request->isJson() || $request->getContent() !== '') {
            return null;
        }

        $query = $this->allowedQuery($request, $allowedQuery);
        $preferences = $this->preferenceVariant($request);

        if ($query === null || $preferences === null) {
            return null;
        }

        $assetVersion = $this->assetVersion($request);

        if ($this->isUncacheableInertiaVisit($request, $assetVersion)) {
            return null;
        }

        $parts = [
            $request->getSchemeAndHttpHost(),
            '/'.ltrim($request->path(), '/'),
            http_build_query($query),
            $request->headers->has('X-Inertia') ? 'inertia' : 'html',
            ...$preferences,
        ];

        $release = app(InstanceVersion::class)->full();
        $brandVersion = $this->brands->version($brandId);

        // version() answers 0 when it could not reach the store.
        if (CacheOutage::isDown()) {
            return null;
        }

        // A page built from a scope's cached data (`shop`) also names that
        // scope's version, so a bump of the scope shows on the next request.
        $scopeVersion = $scope === null ? 0 : $this->brands->scopeVersion($brandId, $scope);

        return sprintf(
            'page:%s:%d%s:%s:%s:%s',
            $brandId,
            $brandVersion,
            $scope === null ? '' : '.'.$scopeVersion,
            $release,
            $assetVersion,
            sha1(implode('|', $parts)),
        );
    }

    /**
     * Marks this request's answer as not for the guest page cache. The
     * middleware reads the mark once the controller has answered; a hit
     * never reaches a controller, so a page is marked on every miss that
     * renders it.
     */
    public static function doNotCache(Request $request): void
    {
        $request->attributes->set(self::OPT_OUT, true);
    }

    /**
     * Marks a paginated answer past the last page as not for the cache: an
     * empty page 7 of a 3-page index is a valid render, and without this
     * every page number up to the limit would be an entry. Page 1 is stored
     * even when empty — it is the index itself, and there is one of it.
     *
     * @param  Paginator<array-key, mixed>  $paginator
     */
    public static function doNotCachePastTheLastPage(Request $request, Paginator $paginator): void
    {
        if ($paginator->isEmpty() && $paginator->currentPage() > 1) {
            self::doNotCache($request);
        }
    }

    public static function isOptedOut(Request $request): bool
    {
        return $request->attributes->get(self::OPT_OUT) === true;
    }

    /**
     * Caps how long this request's answer stays fresh in the cache, should
     * it be stored: the shortest of every cap set during the request wins
     * over the route's TTL. A request attribute, never state on this class,
     * so it ends with the request on an Octane worker. Harmless where nothing
     * stores the answer (a signed-in member, a route without the middleware).
     */
    public static function limitTtl(Request $request, int $seconds): void
    {
        $seconds = max(1, $seconds);
        $current = self::ttlLimit($request);

        $request->attributes->set(self::TTL_LIMIT, $current === null ? $seconds : min($current, $seconds));
    }

    /** The cap {@see limitTtl()} set for this request, or null when nothing did. */
    public static function ttlLimit(Request $request): ?int
    {
        $limit = $request->attributes->get(self::TTL_LIMIT);

        return is_int($limit) ? $limit : null;
    }

    /**
     * The asset version Inertia answers `X-Inertia-Version` with. Computed
     * the way Inertia's own middleware does (the host's
     * `HandleInertiaRequests::version()` defers to it; GuestPageCacheTest
     * pins the two together), because a module cannot import the host's
     * middleware (ArchitectureTest) and Inertia only learns the version once
     * its middleware has run — after this one. The manifest's hash is
     * remembered while its path, mtime and size stay the same
     * ({@see $manifestVersion}), so a request does not read and hash the
     * whole manifest to build a key.
     */
    public function assetVersion(Request $request): string
    {
        $manifest = public_path('build/manifest.json');

        if (config('app.asset_url') || ! is_file($manifest)) {
            return (string) (new InertiaMiddleware)->version($request);
        }

        clearstatcache(true, $manifest);
        $memoKey = $manifest.'|'.(int) filemtime($manifest).'|'.(int) filesize($manifest);

        if (self::$manifestVersion === null || self::$manifestVersion['key'] !== $memoKey) {
            self::$manifestVersion = ['key' => $memoKey, 'version' => (string) hash_file('xxh128', $manifest)];
        }

        return self::$manifestVersion['version'];
    }

    /**
     * @return array{status: int, headers: array<string, list<string|null>>, body: string, nonce: string, correlation: string, freshUntil: int}|null
     */
    public function get(string $key): ?array
    {
        $entry = CacheOutage::attempt('page-cache.get', fn (): mixed => $this->store()->get($key), static fn (): mixed => null);

        if (! is_array($entry)
            || ! is_int($entry['status'] ?? null)
            || ! is_int($entry['freshUntil'] ?? null)
            || ! is_string($entry['body'] ?? null)
            || ! is_array($entry['headers'] ?? null)
            || ! $this->isPlaceholder($entry['nonce'] ?? null)
            || ! $this->isPlaceholder($entry['correlation'] ?? null)) {
            return null;
        }

        /** @var array{status: int, headers: array<string, list<string|null>>, body: string, nonce: string, correlation: string, freshUntil: int} $entry */
        return $entry;
    }

    /**
     * @param  array{freshUntil: int}  $entry
     */
    public function isFresh(array $entry): bool
    {
        return $entry['freshUntil'] > now()->getTimestamp();
    }

    /**
     * The right to refill a stale entry, short and never waited for: the
     * request that gets it renders, the others serve the stale page. On the
     * redis store the lock lives on its `lock_connection` (`default`, the
     * noeviction instance), so an LRU pass cannot hand it to a second
     * renderer; it expires on its own should its holder die.
     */
    public function fillLock(string $key): ?Lock
    {
        return CacheOutage::attempt('page-cache.lock', function () use ($key): ?Lock {
            $store = $this->store()->getStore();

            return $store instanceof LockProvider ? $store->lock('page-fill:'.$key, self::FILL_LOCK_SECONDS) : null;
        }, static fn (): ?Lock => null);
    }

    /**
     * Tries the fill lock without waiting. An unreachable lock store answers
     * false: the caller serves the stale page it already has.
     */
    public function acquire(Lock $lock): bool
    {
        return CacheOutage::attempt('page-cache.lock', static fn (): bool => (bool) $lock->get(), static fn (): bool => false);
    }

    /** Gives the fill lock back; an unreachable lock store lets it expire. */
    public function releaseLock(Lock $lock): void
    {
        CacheOutage::attempt('page-cache.lock', static fn (): bool => $lock->release(), static fn (): bool => false);
    }

    /**
     * Stores the page fresh for `$ttlSeconds` and keeps it as long again
     * as a stale fallback (the class comment's stale-while-revalidate).
     */
    public function put(string $key, SymfonyResponse $response, string $nonce, string $correlationId, int $ttlSeconds): void
    {
        $noncePlaceholder = $this->mintPlaceholder('N');
        $correlationPlaceholder = $this->mintPlaceholder('C');
        $headers = [];

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (in_array(strtolower((string) $name), self::UNSTORED_HEADERS, true)) {
                continue;
            }

            $headers[(string) $name] = array_map(
                fn (?string $value): ?string => $value === null ? null : $this->withNoncePlaceholder($value, $nonce, $noncePlaceholder),
                array_values($values),
            );
        }

        $body = $this->withNoncePlaceholder((string) $response->getContent(), $nonce, $noncePlaceholder);
        $body = str_replace($this->correlationMember($correlationId), $this->correlationMember($correlationPlaceholder), $body);

        $entry = [
            'status' => $response->getStatusCode(),
            'headers' => $headers,
            'body' => $body,
            'nonce' => $noncePlaceholder,
            'correlation' => $correlationPlaceholder,
            'freshUntil' => now()->getTimestamp() + $ttlSeconds,
        ];

        CacheOutage::attempt(
            'page-cache.put',
            fn (): bool => $this->store()->put($key, $entry, $ttlSeconds * (1 + self::GRACE_FACTOR)),
            static fn (): bool => false,
        );
    }

    public function forget(string $key): void
    {
        CacheOutage::attempt('page-cache.forget', fn (): bool => $this->store()->forget($key), static fn (): bool => false);
    }

    /**
     * @param  array{status: int, headers: array<string, list<string|null>>, body: string, nonce: string, correlation: string, freshUntil: int}  $entry
     */
    public function restore(array $entry, string $nonce, string $correlationId): Response
    {
        $body = str_replace(
            [$entry['nonce'], $this->correlationMember($entry['correlation'])],
            [$nonce, $this->correlationMember($correlationId)],
            $entry['body'],
        );

        $response = new Response($body, $entry['status']);

        foreach ($entry['headers'] as $name => $values) {
            $response->headers->set($name, array_map(
                fn (?string $value): ?string => $value === null ? null : str_replace($entry['nonce'], $nonce, $value),
                $values,
            ));
        }

        return $response;
    }

    /**
     * A placeholder only this entry knows: 96 random bits, letters and
     * digits only, so it needs no escaping in an attribute, a header or JSON.
     */
    private function mintPlaceholder(string $kind): string
    {
        return self::PLACEHOLDER_PREFIX.$kind.'_'.bin2hex(random_bytes(12)).'__';
    }

    private function isPlaceholder(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A'.self::PLACEHOLDER_PREFIX.'[NC]_[0-9a-f]{24}__\z/', $value) === 1;
    }

    /**
     * The nonce as it appears in an attribute or a header, and with its
     * slashes escaped as `json_encode()` writes them, should it ever reach
     * the page JSON.
     */
    private function withNoncePlaceholder(string $value, string $nonce, string $placeholder): string
    {
        return str_replace([$nonce, str_replace('/', '\/', $nonce)], $placeholder, $value);
    }

    /**
     * The three preference cookies reduced to what the shell renders from
     * them (`HandleAppearance`, `HandleInertiaRequests`' `sidebarOpen` and
     * `cookiePreferences`), or null when one of them holds a value the shell
     * never writes — such a request bypasses the cache rather than adding a
     * variant. An absent cookie and its default render alike and share an
     * entry; with functional storage refused, the `appearance` cookie is
     * ignored, as `HandleAppearance` ignores it.
     *
     * @return list<string>|null
     */
    private function preferenceVariant(Request $request): ?array
    {
        $cookies = $request->cookies->all();
        $choice = $cookies[CookiePreferences::COOKIE] ?? null;
        $appearance = $cookies['appearance'] ?? null;
        $sidebar = $cookies['sidebar_state'] ?? null;

        if (($choice !== null && ! in_array($choice, [CookiePreferences::value(true), CookiePreferences::value(false)], true))
            || ($appearance !== null && ! in_array($appearance, self::APPEARANCES, true))
            || ($sidebar !== null && ! in_array($sidebar, self::SIDEBAR_STATES, true))) {
            return null;
        }

        $refused = $choice === CookiePreferences::value(false);

        return [
            match ($choice) {
                null => 'functional:unset',
                CookiePreferences::value(true) => 'functional:granted',
                default => 'functional:refused',
            },
            'appearance:'.($refused ? 'system' : ($appearance ?? 'system')),
            'sidebar:'.($sidebar === 'false' ? 'closed' : 'open'),
        ];
    }

    /**
     * The shared `correlationId` prop as `json_encode()` writes it, in the
     * Inertia JSON response and in the page script of the HTML one alike.
     */
    private function correlationMember(string $correlationId): string
    {
        return '"correlationId":'.json_encode($correlationId);
    }

    /**
     * The request's query, sorted, when every parameter is one the route
     * allows, short and written the one way every reader agrees on: plain
     * digits without a leading zero. The paginator reads `page=02`, `page=+2`
     * or `page= 2` as page 1 (`filter_var(..., FILTER_VALIDATE_INT)`) while a
     * looser reading says 2, so such a request bypasses the cache rather than
     * risk storing one page under another's key. `page=0` and `page=1` render
     * the index itself and share its entry.
     *
     * @param  list<string>  $allowed
     * @return array<string, string>|null
     */
    private function allowedQuery(Request $request, array $allowed): ?array
    {
        $query = [];

        foreach ($request->query->all() as $name => $value) {
            $limit = in_array($name, $allowed, true) ? (self::QUERY_LIMITS[$name] ?? null) : null;

            if ($limit === null || ! is_string($value) || strlen($value) > $limit || ! ctype_digit($value) || $value !== (string) (int) $value) {
                return null;
            }

            if ($name === 'page' && (int) $value <= 1) {
                continue;
            }

            $query[(string) $name] = $value;
        }

        ksort($query);

        return $query;
    }

    /**
     * An Inertia visit is cacheable as a full visit of the current asset
     * version only. A stale version must reach Inertia's middleware, which
     * answers 409 and makes the browser reload; a partial reload, a reset or
     * a precognitive request carries free-form headers no key should hold.
     */
    private function isUncacheableInertiaVisit(Request $request, string $assetVersion): bool
    {
        if ($request->headers->has('Precognition')) {
            return true;
        }

        foreach (array_keys($request->headers->all()) as $name) {
            if (str_starts_with((string) $name, 'x-inertia-') && $name !== 'x-inertia-version') {
                return true;
            }
        }

        return $request->headers->has('X-Inertia')
            && (string) $request->headers->get('X-Inertia-Version', '') !== $assetVersion;
    }

    private function store(): Repository
    {
        return Cache::store((string) config('cache.brand_store'));
    }
}
