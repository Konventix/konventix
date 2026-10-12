<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware as InertiaMiddleware;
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
 *
 * The key is `page:{brand}:{brand version}:{release}:{asset version}:{hash}`.
 * The brand version moves on every brand bump (`BrandCache`, §4a) and on
 * `page-cache:clear`; the asset version is the one Inertia compares
 * (`X-Inertia-Version`), so a deploy starts from an empty cache.
 *
 * What may vary a page for a guest is the host, the path, the paging query
 * and the three unencrypted preference cookies the shell reads. Anything else
 * a request can choose freely — other query parameters, Inertia partial
 * reloads, an outdated asset version — makes the request uncacheable
 * (`key()` answers null) instead of becoming part of the key: an LRU
 * instance shared with the brand data cache must not hold one entry per
 * random `?utm_…` value.
 */
final class GuestPageCache
{
    public const string NONCE = '__KX_CSP_NONCE__';

    public const string CORRELATION = '__KX_CORRELATION_ID__';

    public const string HEADER = 'X-Page-Cache';

    /**
     * Query parameters an opted-in route reads (`paginate()` and
     * `simplePaginate()` on the news and gallery indexes), with the longest
     * value accepted. Any other parameter bypasses the cache.
     */
    private const array QUERY_ALLOWLIST = ['page' => 6];

    /** @var list<string> the shell's preference cookies (unencrypted, bootstrap/app.php) */
    private const array VARY_COOKIES = ['sidebar_state', 'appearance', 'cookie_preferences'];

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
    public function key(Request $request, string $brandId): ?string
    {
        $query = $this->allowedQuery($request);
        $assetVersion = $this->assetVersion($request);

        if ($query === null || $this->isUncacheableInertiaVisit($request, $assetVersion)) {
            return null;
        }

        $parts = [
            $request->getSchemeAndHttpHost(),
            '/'.ltrim($request->path(), '/'),
            http_build_query($query),
            $request->headers->has('X-Inertia') ? 'inertia' : 'html',
        ];

        foreach (self::VARY_COOKIES as $cookie) {
            $parts[] = (string) $request->cookies->get($cookie, '');
        }

        $release = (string) (config('app.version') ?: 'dev');

        return sprintf(
            'page:%s:%d:%s:%s:%s',
            $brandId,
            $this->brands->version($brandId),
            $release,
            $assetVersion,
            sha1(implode('|', $parts)),
        );
    }

    /**
     * The asset version Inertia answers `X-Inertia-Version` with. Computed
     * the way Inertia's own middleware does (the host's
     * `HandleInertiaRequests::version()` defers to it; GuestPageCacheTest
     * pins the two together), because a module cannot import the host's
     * middleware (ArchitectureTest) and Inertia only learns the version once
     * its middleware has run — after this one.
     */
    public function assetVersion(Request $request): string
    {
        return (string) (new InertiaMiddleware)->version($request);
    }

    /**
     * @return array{status: int, headers: array<string, list<string|null>>, body: string}|null
     */
    public function get(string $key): ?array
    {
        $entry = $this->store()->get($key);

        if (! is_array($entry) || ! is_int($entry['status'] ?? null) || ! is_string($entry['body'] ?? null) || ! is_array($entry['headers'] ?? null)) {
            return null;
        }

        /** @var array{status: int, headers: array<string, list<string|null>>, body: string} $entry */
        return $entry;
    }

    public function put(string $key, SymfonyResponse $response, string $nonce, string $correlationId, int $ttlSeconds): void
    {
        $headers = [];

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            if (in_array(strtolower((string) $name), self::UNSTORED_HEADERS, true)) {
                continue;
            }

            $headers[(string) $name] = array_map(
                fn (?string $value): ?string => $value === null ? null : $this->withNoncePlaceholder($value, $nonce),
                array_values($values),
            );
        }

        $body = $this->withNoncePlaceholder((string) $response->getContent(), $nonce);
        $body = str_replace($this->correlationMember($correlationId), $this->correlationMember(self::CORRELATION), $body);

        $this->store()->put($key, [
            'status' => $response->getStatusCode(),
            'headers' => $headers,
            'body' => $body,
        ], $ttlSeconds);
    }

    /**
     * @param  array{status: int, headers: array<string, list<string|null>>, body: string}  $entry
     */
    public function restore(array $entry, string $nonce, string $correlationId): Response
    {
        $body = str_replace(
            [self::NONCE, $this->correlationMember(self::CORRELATION)],
            [$nonce, $this->correlationMember($correlationId)],
            $entry['body'],
        );

        $response = new Response($body, $entry['status']);

        foreach ($entry['headers'] as $name => $values) {
            $response->headers->set($name, array_map(
                fn (?string $value): ?string => $value === null ? null : str_replace(self::NONCE, $nonce, $value),
                $values,
            ));
        }

        return $response;
    }

    /**
     * The nonce as it appears in an attribute or a header, and with its
     * slashes escaped as `json_encode()` writes them, should it ever reach
     * the page JSON.
     */
    private function withNoncePlaceholder(string $value, string $nonce): string
    {
        return str_replace([$nonce, str_replace('/', '\/', $nonce)], self::NONCE, $value);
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
     * The request's query, sorted, when every parameter is on the allowlist
     * and short; null otherwise.
     *
     * @return array<string, string>|null
     */
    private function allowedQuery(Request $request): ?array
    {
        $query = [];

        foreach ($request->query->all() as $name => $value) {
            $limit = self::QUERY_ALLOWLIST[$name] ?? null;

            if ($limit === null || ! is_string($value) || $value === '' || strlen($value) > $limit || ! ctype_digit($value)) {
                return null;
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
