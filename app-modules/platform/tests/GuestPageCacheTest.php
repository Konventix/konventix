<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\RendersGuestForm;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\GuestPageCache;
use Konventix\Platform\Data\Blocks\TextBlockData;
use Konventix\Platform\Http\Middleware\ResolveBrand;
use Konventix\Platform\Http\Middleware\ServeGuestPageCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\StaticPage;
use Laravel\Pennant\Feature;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The guest page cache (spec 0.24.0 §4b, Review Focus 1–3): anonymous GETs of
 * opted-in public pages come from the cache with this request's nonce and
 * correlation id, never with a cookie, and never for anyone who carries a
 * session.
 */
beforeEach(function (): void {
    // Serializing like Redis does, through the unserialize allowlist
    // (.ai/rules/config.md): a stored page must be plain arrays.
    config([
        'cache.stores.page-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'page-cache-test',
        'platform.page_cache.enabled' => true,
        'security.csp.mode' => 'enforce',
    ]);

    // A brand-cache version memoised before the store switch above would
    // name a generation the new store never saw.
    app()->forgetScopedInstances();
});

/** The request boundary FPM and Octane give (tests.md). */
function pageCacheNextRequest(): void
{
    app()->forgetScopedInstances();
    Feature::flushCache();
}

function pageCacheNonce(TestResponse $response): string
{
    preg_match("/'nonce-([^']+)'/", (string) $response->headers->get('Content-Security-Policy'), $match);

    return $match[1] ?? '';
}

function pageCacheSessionCookie(Brand $brand): string
{
    return Str::slug((string) config('app.name'), '_').'_'.$brand->slug.'_session';
}

function pageCacheCookie(TestResponse $response, string $name): ?Cookie
{
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === $name) {
            return $cookie;
        }
    }

    return null;
}

it('serves the second guest request from the cache with a fresh nonce, correlation id and no cookies', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create(['title' => 'Cached headline']);

    $first = $this->get('/news', ['X-Request-ID' => 'first-request-0001']);
    $first->assertOk()->assertHeader('X-Page-Cache', 'miss')->assertSee('Cached headline');
    expect($first->headers->getCookies())->toBe([]);
    $firstNonce = pageCacheNonce($first);
    expect($firstNonce)->not->toBe('')
        ->and($first->getContent())->toContain('nonce="'.$firstNonce.'"');

    pageCacheNextRequest();
    $second = $this->get('/news', ['X-Request-ID' => 'second-request-0002']);

    $second->assertOk()->assertHeader('X-Page-Cache', 'hit')->assertSee('Cached headline');
    $nonce = pageCacheNonce($second);
    expect($second->headers->getCookies())->toBe([])
        ->and($nonce)->not->toBe($firstNonce)
        ->and($second->getContent())->toContain('nonce="'.$nonce.'"')
        ->not->toContain($firstNonce)
        ->not->toContain(GuestPageCache::PLACEHOLDER_PREFIX)
        ->toContain('"correlationId":"second-request-0002"')
        ->not->toContain('first-request-0001')
        // The global middleware still dresses a hit.
        ->and($second->headers->get('X-Request-ID'))->toBe('second-request-0002')
        ->and($second->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($second->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('answers a hit before any session starts, with no query at all', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'hit');

    pageCacheNextRequest();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $hit = $this->get('/news');
    DB::disableQueryLog();

    $hit->assertHeader('X-Page-Cache', 'hit');
    $queries = array_map(fn (array $query): string => $query['query'], DB::getQueryLog());

    // The host map and the brand row both come from the brand cache
    // (0.24.2 B8): no brand row, no session, no content.
    expect($queries)->toBe([])
        ->and(request()->hasSession())->toBeFalse();
});

it('sits after ResolveBrand and before the cookie and session middleware', function (): void {
    $route = Route::getRoutes()->getByName('content.index');
    $stack = app(Router::class)->gatherRouteMiddleware($route);
    $position = fn (string $class): int|false => array_search($class, array_map(
        fn (string $middleware): string => Str::before($middleware, ':'),
        $stack,
    ), true);

    expect($position(ServeGuestPageCache::class))->not->toBeFalse()
        ->and($position(ResolveBrand::class))->toBeLessThan($position(ServeGuestPageCache::class))
        ->and($position(ServeGuestPageCache::class))->toBeLessThan($position(EncryptCookies::class))
        ->and($position(EncryptCookies::class))->toBeLessThan($position(StartSession::class));
});

it('never reads or writes the cache for a request with the brand session cookie or a remember cookie', function (): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create();

    // Warm the cache, so a read would show as a hit.
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    pageCacheNextRequest();
    $this->withUnencryptedCookie(pageCacheSessionCookie($brand), 'x')
        ->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');

    pageCacheNextRequest();
    $this->withUnencryptedCookie('remember_web_'.sha1('x'), 'x')
        ->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');

    pageCacheNextRequest();
    $user = User::factory()->create();
    $this->actingAs($user)->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('does not write the cache for a request with a session cookie', function (): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create();

    $this->withUnencryptedCookie(pageCacheSessionCookie($brand), 'x')->get('/news')->assertHeaderMissing('X-Page-Cache');

    // The cookie was this one visitor's; the next one arrives without.
    $this->unencryptedCookies = [];
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
});

it('keeps a page with a guest form block out of the cache', function (): void {
    $brand = $this->withBrand();

    app(BlockRegistry::class)->register(new class implements BlockType, RendersGuestForm
    {
        public function key(): string
        {
            return 'guest-form-probe';
        }

        public function module(): string
        {
            return 'platform';
        }

        public function component(): string
        {
            return 'platform/blocks/TextBlock';
        }

        public function dataClass(): string
        {
            return TextBlockData::class;
        }
    });

    $page = StaticPage::factory()->published()->make([
        'slug' => 'contact',
        'blocks' => [['type' => 'guest-form-probe', 'data' => ['heading' => null, 'body' => 'Write to us']]],
    ]);
    $page->brand_id = $brand->getKey();
    $page->save();

    $this->get('/pages/contact')->assertOk()->assertHeaderMissing('X-Page-Cache');

    pageCacheNextRequest();
    $this->get('/pages/contact')->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('caches a static page without a form block', function (): void {
    $brand = $this->withBrand();
    $page = StaticPage::factory()->published()->make(['slug' => 'about']);
    $page->brand_id = $brand->getKey();
    $page->save();

    $this->get('/pages/about')->assertOk()->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/pages/about')->assertOk()->assertHeader('X-Page-Cache', 'hit');
});

it('keeps a page with a block that limits its freshness no longer fresh than that block', function (): void {
    // Frozen, so a second boundary between a write and its check cannot shift a TTL.
    $this->freezeTime();
    $brand = $this->withBrand();
    blockCacheProbe('probe-limited', viewerIndependent: true, limit: 15);
    $page = StaticPage::factory()->published()->make([
        'slug' => 'sale',
        'blocks' => [['type' => 'probe-limited', 'data' => []]],
    ]);
    $page->brand_id = $brand->getKey();
    $page->save();

    $this->get('/pages/sale')->assertOk()->assertHeader('X-Page-Cache', 'miss');
    $entry = app(GuestPageCache::class)->get((string) app(GuestPageCache::class)->key(Request::create(url('/pages/sale')), (string) $brand->getKey()));
    expect($entry['freshUntil'] - now()->getTimestamp())->toBe(15);

    $this->travel(10)->seconds();
    pageCacheNextRequest();
    $this->get('/pages/sale')->assertHeader('X-Page-Cache', 'hit');

    // Past the block's 15 s, well inside the route's 60 s: refilled, not a hit.
    $this->travel(6)->seconds();
    pageCacheNextRequest();
    $this->get('/pages/sale')->assertHeader('X-Page-Cache', 'miss');
});

it('keeps the route\'s ttl for a page whose blocks set no limit', function (): void {
    $this->freezeTime();
    $brand = $this->withBrand();
    $page = StaticPage::factory()->published()->make(['slug' => 'plain']);
    $page->brand_id = $brand->getKey();
    $page->save();

    $this->get('/pages/plain')->assertHeader('X-Page-Cache', 'miss');
    $entry = app(GuestPageCache::class)->get((string) app(GuestPageCache::class)->key(Request::create(url('/pages/plain')), (string) $brand->getKey()));

    expect($entry['freshUntil'] - now()->getTimestamp())->toBe((int) config('platform.page_cache.ttl'));
});

it('takes the shortest limit set during a request, never less than a second', function (): void {
    $request = Request::create('/');

    expect(GuestPageCache::ttlLimit($request))->toBeNull();

    GuestPageCache::limitTtl($request, 30);
    GuestPageCache::limitTtl($request, 12);
    GuestPageCache::limitTtl($request, 40);
    expect(GuestPageCache::ttlLimit($request))->toBe(12);

    GuestPageCache::limitTtl($request, -5);
    expect(GuestPageCache::ttlLimit($request))->toBe(1)
        ->and(GuestPageCache::ttlLimit(Request::create('/')))->toBeNull();
});

it('lets a guest who saw a cached page sign in without a 419', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();
    // CSRF verification is skipped under the test runner; this test needs it.
    app()->instance('env', 'staging');

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $cached = $this->get('/news')->assertHeader('X-Page-Cache', 'hit');
    expect($cached->headers->getCookies())->toBe([]);

    // The login page is not cached: it starts the session the form needs.
    pageCacheNextRequest();
    $login = $this->get('/login')->assertOk()->assertHeaderMissing('X-Page-Cache');
    $session = pageCacheCookie($login, (string) config('session.cookie'));
    $xsrf = pageCacheCookie($login, 'XSRF-TOKEN');
    expect($session)->not->toBeNull()->and($xsrf)->not->toBeNull();

    pageCacheNextRequest();
    $this->withUnencryptedCookie($session->getName(), (string) $session->getValue())
        ->withUnencryptedCookie('XSRF-TOKEN', (string) $xsrf->getValue())
        ->post('/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password'], ['X-XSRF-TOKEN' => (string) $xsrf->getValue()])
        ->assertStatus(302);
});

it('gives a guest from a cached page a session to post the footer dialogs with', function (): void {
    $this->withBrand();
    app()->instance('env', 'staging');

    // Without one, the cookie dialog's write is refused...
    $this->post('/cookie-preferences', ['functional' => true])->assertStatus(419);

    // ...and with the primer's session it goes through.
    pageCacheNextRequest();
    $primer = $this->get('/session/start')->assertNoContent()->assertHeaderMissing('X-Page-Cache');
    $session = pageCacheCookie($primer, (string) config('session.cookie'));
    $xsrf = pageCacheCookie($primer, 'XSRF-TOKEN');
    expect($session)->not->toBeNull()->and($xsrf)->not->toBeNull()
        ->and($primer->headers->hasCacheControlDirective('no-store'))->toBeTrue();

    pageCacheNextRequest();
    $this->withUnencryptedCookie($session->getName(), (string) $session->getValue())
        ->withUnencryptedCookie('XSRF-TOKEN', (string) $xsrf->getValue())
        ->post('/cookie-preferences', ['functional' => true], ['X-XSRF-TOKEN' => (string) $xsrf->getValue()])
        ->assertRedirect();
});

it('keeps Inertia visits and full page loads apart, and leaves stale versions and partial reloads to Inertia', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();
    $version = app(GuestPageCache::class)->assetVersion(Request::create('/news'));
    $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => $version];

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    pageCacheNextRequest();
    $this->get('/news', $inertia)->assertOk()->assertHeader('X-Page-Cache', 'miss')->assertHeader('X-Inertia', 'true');

    pageCacheNextRequest();
    $hit = $this->get('/news', $inertia)->assertOk()->assertHeader('X-Page-Cache', 'hit');
    expect($hit->json('component'))->toBe('content/Index');

    pageCacheNextRequest();
    $this->get('/news', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'stale'])
        ->assertStatus(409)->assertHeaderMissing('X-Page-Cache');

    pageCacheNextRequest();
    $this->get('/news', [...$inertia, 'X-Inertia-Partial-Component' => 'content/Index', 'X-Inertia-Partial-Data' => 'entries'])
        ->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('caches only the query parameters its route allows', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->count(11)->create();

    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'hit');

    pageCacheNextRequest();
    $this->get('/news?utm_source=x')->assertOk()->assertHeaderMissing('X-Page-Cache');
    pageCacheNextRequest();
    $this->get('/news?page=abc')->assertOk()->assertHeaderMissing('X-Page-Cache');

    // A route that does not paginate allows no query at all.
    pageCacheNextRequest();
    $this->get('/events?page=2')->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('accepts three digits of a page number at most and only where the route allows it', function (): void {
    $brand = $this->withBrand();
    $pages = app(GuestPageCache::class);
    $key = fn (string $uri, array $allowed): ?string => $pages->key(Request::create($uri), (string) $brand->getKey(), $allowed);

    // Every digit more is ten times the entries one script can make.
    expect($key('/news?page=999', ['page']))->toBeString()
        ->and($key('/news?page=1000', ['page']))->toBeNull()
        ->and($key('/news?page=2', []))->toBeNull()
        ->and($key('/news', []))->toBeString();
});

it('shares the index entry for page 1 and page 0', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->count(11)->create();

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    foreach (['/news?page=1', '/news?page=0'] as $uri) {
        pageCacheNextRequest();
        $this->get($uri)->assertHeader('X-Page-Cache', 'hit');
    }

    pageCacheNextRequest();
    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'miss');
});

it('bypasses a page number the paginator reads differently from its digits', function (string $page): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->count(11)->create();

    // The paginator renders these as page 1 (`FILTER_VALIDATE_INT` refuses a
    // leading zero), a looser reading as another page: neither may be stored
    // under, or served from, a different page's key.
    $request = Request::create('/news?page='.rawurlencode($page));
    expect(app(GuestPageCache::class)->key($request, (string) $brand->getKey(), ['page']))->toBeNull();

    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    pageCacheNextRequest();
    $response = $this->get('/news?page='.rawurlencode($page))->assertOk();

    // `TrimStrings` runs first and makes ` 2` a plain `2` for the cache and
    // the paginator alike: page 2's own entry, rightly.
    if ($page === ' 2') {
        $response->assertHeader('X-Page-Cache', 'hit');
        expect((string) $response->getContent())->toMatch('/current_page(&quot;|"):2\b/');
    } else {
        $response->assertHeaderMissing('X-Page-Cache');
    }

    // And the two real pages still answer what was stored for them.
    pageCacheNextRequest();
    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'hit');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'hit');
})->with(['02', '010', '+2', ' 2', '2.0', '-1']);

it('bypasses a GET that carries a body, which could choose the page through input()', function (): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->count(11)->create();
    $pages = app(GuestPageCache::class);

    $json = Request::create('/news', 'GET', server: ['CONTENT_TYPE' => 'application/json'], content: '{"page":2}');
    $form = Request::create('/news', 'GET', content: 'page=2');
    expect($json->input('page'))->toBe(2)
        ->and($pages->key($json, (string) $brand->getKey(), ['page']))->toBeNull()
        ->and($pages->key($form, (string) $brand->getKey(), ['page']))->toBeNull();

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    // The JSON body picks page 2 while the query names the index: no hit
    // of the index, and nothing stored under its key.
    pageCacheNextRequest();
    $this->call('GET', '/news', server: ['CONTENT_TYPE' => 'application/json'], content: '{"page":2}')
        ->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('does not store a page past the last one', function (string $index): void {
    $this->activateModule('gallery', $this->withBrand());

    $this->get($index.'?page=7')->assertOk()->assertHeaderMissing('X-Page-Cache');
    pageCacheNextRequest();
    $this->get($index.'?page=7')->assertOk()->assertHeaderMissing('X-Page-Cache');

    // The index itself is stored even with nothing on it.
    pageCacheNextRequest();
    $this->get($index)->assertOk()->assertHeader('X-Page-Cache', 'miss');
})->with(['news' => '/news', 'gallery' => '/gallery']);

it('serves the stale page while one request refills it', function (): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create(['title' => 'First headline']);

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    $key = app(GuestPageCache::class)->key(Request::create(url('/news')), (string) $brand->getKey());
    expect(app(GuestPageCache::class)->get((string) $key))->not->toBeNull();

    // Past the TTL, inside the grace.
    $this->travel(61)->seconds();

    // Another request is already rendering: this one gets the stale page.
    $lock = app(GuestPageCache::class)->fillLock((string) $key);
    expect($lock?->get())->toBeTrue();

    pageCacheNextRequest();
    $this->get('/news')->assertOk()->assertHeader('X-Page-Cache', 'stale')->assertSee('First headline');

    // Once nobody holds the lock, the next request refills and is fresh again.
    $lock->release();
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'hit');

    // Past TTL and grace the entry is gone.
    $this->travel(121)->seconds();
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
});

it('drops a stale entry whose refill may no longer be stored', function (): void {
    $this->withBrand();
    $answer = 'cached';
    Route::middleware(['web', 'guest-page-cache'])->get('/__page-cache-probe/refill', function (Request $request) use (&$answer) {
        if ($answer === 'opted out') {
            GuestPageCache::doNotCache($request);
        }

        return response($answer);
    });

    $this->get('/__page-cache-probe/refill')->assertHeader('X-Page-Cache', 'miss');
    $this->travel(61)->seconds();
    $answer = 'opted out';

    pageCacheNextRequest();
    $this->get('/__page-cache-probe/refill')->assertSee('opted out')->assertHeaderMissing('X-Page-Cache');

    // Not the old page for the rest of its grace: the next guest renders too.
    pageCacheNextRequest();
    $this->get('/__page-cache-probe/refill')->assertSee('opted out')->assertHeaderMissing('X-Page-Cache');
});

it('keeps and serves the stale entry when its refill fails', function (): void {
    $brand = $this->withBrand();
    $answer = 'cached';
    Route::middleware(['web', 'guest-page-cache'])->get('/__page-cache-probe/failing', function () use (&$answer) {
        if ($answer === 'broken') {
            throw new RuntimeException('The refill failed.');
        }

        return response($answer);
    });

    $this->get('/__page-cache-probe/failing')->assertHeader('X-Page-Cache', 'miss');
    $this->travel(61)->seconds();
    $answer = 'broken';

    // The 500 the pipeline renders is not what the guest gets: the old page is.
    pageCacheNextRequest();
    $this->get('/__page-cache-probe/failing')->assertOk()->assertHeader('X-Page-Cache', 'stale')->assertSee('cached');

    // Kept, not dropped: the next guest gets it too, and its refill is tried again.
    pageCacheNextRequest();
    $this->get('/__page-cache-probe/failing')->assertOk()->assertHeader('X-Page-Cache', 'stale')->assertSee('cached');
    $key = (string) app(GuestPageCache::class)->key(Request::create(url('/__page-cache-probe/failing')), (string) $brand->getKey());
    expect(app(GuestPageCache::class)->get($key))->not->toBeNull();

    $answer = 'repaired';
    pageCacheNextRequest();
    $this->get('/__page-cache-probe/failing')->assertOk()->assertHeader('X-Page-Cache', 'miss')->assertSee('repaired');
});

it('answers a failing page with its 500 when there is no stale entry to fall back on', function (): void {
    $this->withBrand();
    Route::middleware(['web', 'guest-page-cache'])->get('/__page-cache-probe/broken', function (): never {
        throw new RuntimeException('Nothing to fall back on.');
    });

    $this->get('/__page-cache-probe/broken')->assertInternalServerError()->assertHeaderMissing('X-Page-Cache');
});

it('drops a stale entry whose refill answers 404', function (): void {
    $brand = $this->withBrand();
    $found = true;
    Route::middleware(['web', 'guest-page-cache'])->get('/__page-cache-probe/gone', function () use (&$found) {
        abort_unless($found, 404);

        return response('still here');
    });

    $this->get('/__page-cache-probe/gone')->assertHeader('X-Page-Cache', 'miss');
    $this->travel(61)->seconds();
    $found = false;

    pageCacheNextRequest();
    $this->get('/__page-cache-probe/gone')->assertNotFound()->assertHeaderMissing('X-Page-Cache');

    // Gone from the store, not left for the rest of its grace.
    $key = (string) app(GuestPageCache::class)->key(Request::create(url('/__page-cache-probe/gone')), (string) $brand->getKey());
    expect(app(GuestPageCache::class)->get($key))->toBeNull();
});

it('bypasses the cache for a preference cookie with a value the shell never writes', function (string $cookie, string $value): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();

    // Neither read nor written: no `X-Page-Cache` header at all, which the
    // middleware sets on every store.
    $this->withUnencryptedCookie($cookie, $value)->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
    pageCacheNextRequest();
    $this->withUnencryptedCookie($cookie, $value)->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
})->with([
    'appearance' => ['appearance', 'x'.bin2hex(random_bytes(8))],
    'sidebar_state' => ['sidebar_state', 'x'.bin2hex(random_bytes(8))],
    'cookie_preferences' => ['cookie_preferences', 'functional='.bin2hex(random_bytes(8))],
]);

it('keeps the appearance variants apart and never serves a dark page to a light visitor', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();
    $isDark = fn (TestResponse $response): bool => preg_match('/<html[^>]*class="[^"]*\bdark\b/', (string) $response->getContent()) === 1;

    $dark = $this->withUnencryptedCookie('appearance', 'dark')->get('/news')->assertHeader('X-Page-Cache', 'miss');
    expect($isDark($dark))->toBeTrue();

    $this->unencryptedCookies = [];
    pageCacheNextRequest();
    $light = $this->withUnencryptedCookie('appearance', 'light')->get('/news')->assertHeader('X-Page-Cache', 'miss');
    expect($isDark($light))->toBeFalse();

    pageCacheNextRequest();
    $lightHit = $this->get('/news')->assertHeader('X-Page-Cache', 'hit');
    expect($isDark($lightHit))->toBeFalse();

    $this->unencryptedCookies = [];
    pageCacheNextRequest();
    $darkHit = $this->withUnencryptedCookie('appearance', 'dark')->get('/news')->assertHeader('X-Page-Cache', 'hit');
    expect($isDark($darkHit))->toBeTrue();

    // No cookie and `system` render alike and share one entry; so does a
    // `dark` cookie the visitor's refusal of functional storage voids
    // (HandleAppearance).
    $this->unencryptedCookies = [];
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->withUnencryptedCookie('appearance', 'system')->get('/news')->assertHeader('X-Page-Cache', 'hit');
});

it('never caches a request that carries an Authorization header', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news', ['Authorization' => 'Bearer x'])->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('mints a placeholder per entry, so text on a page cannot claim the nonce', function (): void {
    $this->withBrand();
    // The old fixed placeholder and one shaped like the new ones, as page text.
    ContentEntry::factory()->published()->create(['title' => 'Probe __KX_CSP_NONCE__ and __KX_N_000000000000000000000000__']);

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $hit = $this->get('/news')->assertHeader('X-Page-Cache', 'hit');
    $nonce = pageCacheNonce($hit);

    expect($nonce)->not->toBe('')
        ->and($hit->getContent())
        ->toContain('Probe __KX_CSP_NONCE__ and __KX_N_000000000000000000000000__')
        ->toContain('nonce="'.$nonce.'"')
        ->and(substr_count((string) $hit->getContent(), $nonce))
        ->toBe(substr_count((string) $hit->getContent(), 'nonce="'.$nonce.'"'));
});

it('puts this request\'s correlation id into an Inertia hit', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();
    $inertia = ['X-Inertia' => 'true', 'X-Inertia-Version' => app(GuestPageCache::class)->assetVersion(Request::create('/news'))];

    $this->get('/news', [...$inertia, 'X-Request-ID' => 'inertia-first-0001'])->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $hit = $this->get('/news', [...$inertia, 'X-Request-ID' => 'inertia-second-0002'])->assertHeader('X-Page-Cache', 'hit');

    expect($hit->json('props.correlationId'))->toBe('inertia-second-0002')
        ->and($hit->getContent())->not->toContain('inertia-first-0001');
});

it('starts empty for the brand once an observed model changes', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();
    $item = BrandMenuItem::factory()->create(['label' => 'Menu before', 'position' => 0]);

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss')->assertSee('Menu before');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'hit');

    // A plain Eloquent save: InvalidateBrandCache observes it and bumps the
    // brand after commit, which moves every page key of the brand.
    $item->update(['label' => 'Menu after']);
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss')->assertSee('Menu after')->assertDontSee('Menu before');
});

it('honours a controller\'s opt-out and an explicit private or no-store, and stores an undecided answer', function (): void {
    $this->withBrand();
    Route::middleware(['web', 'guest-page-cache'])->group(function (): void {
        Route::get('/__page-cache-probe/undecided', fn () => response('undecided'));
        Route::get('/__page-cache-probe/no-cache', fn () => response('no-cache')->header('Cache-Control', 'no-cache'));
        Route::get('/__page-cache-probe/opted-out', function (Request $request) {
            GuestPageCache::doNotCache($request);

            return response('opted out');
        });
        Route::get('/__page-cache-probe/private', fn () => response('private')->header('Cache-Control', 'max-age=0, private'));
        Route::get('/__page-cache-probe/no-store', fn () => response('no-store')->header('Cache-Control', 'no-store'));
    });

    $this->get('/__page-cache-probe/undecided')->assertOk()->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/__page-cache-probe/no-cache')->assertOk()->assertHeader('X-Page-Cache', 'miss');

    foreach (['opted-out', 'private', 'no-store'] as $probe) {
        pageCacheNextRequest();
        $this->get('/__page-cache-probe/'.$probe)->assertOk()->assertHeaderMissing('X-Page-Cache');
    }
});

it('puts the session primer behind its own per-IP budget', function (): void {
    expect(Route::getRoutes()->getByName('platform.session.start')->gatherMiddleware())
        ->toContain('throttle:platform-session-start');
});

it('lets HEAD read a cached page but never fill one', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();

    $this->call('HEAD', '/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->call('HEAD', '/news')->assertOk()->assertHeader('X-Page-Cache', 'hit');
});

it('starts empty after a brand bump and after page-cache:clear', function (): void {
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create();

    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'hit');

    app(BrandCache::class)->bump($brand->getKey());
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    Artisan::call('page-cache:clear', ['brand' => $brand->slug]);
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    Artisan::call('page-cache:clear');
    pageCacheNextRequest();
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');
});

it('refuses page-cache:clear for an unknown brand', function (): void {
    $this->artisan('page-cache:clear', ['brand' => 'no-such-brand'])->assertFailed();
});

it('caches nothing that is not a 200', function (): void {
    $this->withBrand();

    $this->get('/news/no-such-entry')->assertNotFound()->assertHeaderMissing('X-Page-Cache');
});

it('does nothing when disabled', function (): void {
    config(['platform.page_cache.enabled' => false]);
    $this->withBrand();

    $this->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('opts in the public pages and the shop, and none of the forms, the cart or the account', function (): void {
    $optedIn = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => in_array('guest-page-cache', array_map(
            fn (string $middleware): string => Str::before($middleware, ':'),
            array_filter($route->gatherMiddleware(), 'is_string'),
        ), true))
        ->map(fn ($route): ?string => $route->getName())
        ->sort()
        ->values()
        ->all();

    expect($optedIn)->toBe([
        'agenda.programme',
        'commerce.shop.index',
        'commerce.shop.show',
        'community.profile.show',
        'competition.event.tournaments',
        'competition.match.page',
        'competition.page',
        'competition.team.page',
        'content.announcements',
        'content.index',
        'content.show',
        'event.index',
        'event.show',
        'faq.index',
        'gallery.index',
        'gallery.show',
        'home',
        'home.plain',
        'platform.pages.show',
        'policies.show',
        'support.known-issues',
        'venue.show',
    ]);

    // Only the paginated indexes read a query.
    expect(Route::getRoutes()->getByName('content.index')->gatherMiddleware())->toContain('guest-page-cache:page')
        ->and(Route::getRoutes()->getByName('gallery.index')->gatherMiddleware())->toContain('guest-page-cache:page')
        ->and(Route::getRoutes()->getByName('event.index')->gatherMiddleware())->toContain('guest-page-cache');
});

/**
 * #764: under Octane the session Store is built at worker boot with the
 * default cookie name, so the browser never carries the brand-scoped name
 * ResolveBrand writes into `session.cookie`. Built here before the brand
 * resolves, in the same order.
 */
function pageCacheBuildStoreBeforeBrand(): void
{
    config(['session.cookie' => 'konventix-session']);
    app('session')->forgetDrivers();
    app('session')->driver();
}

it('never shows a signed-in visitor\'s page to the next guest when the session Store carries the default cookie name', function (): void {
    pageCacheBuildStoreBeforeBrand();
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create();
    $owner = User::factory()->create(['name' => 'Owner Orson']);

    // Signed in through a real session, as in production: the guard has no
    // user before StartSession, and the cookie has the Store's name.
    $store = app('session')->driver();
    $store->setId(str_repeat('a', 40));
    $store->put(auth()->guard()->getName(), $owner->getKey());
    $store->save();

    $signedIn = $this->withUnencryptedCookie($store->getName(), $store->getId())->get('/news')->assertOk();
    $signedIn->assertInertia(fn ($page) => $page->where('auth.user.name', 'Owner Orson'))->assertHeaderMissing('X-Page-Cache');
    $this->unencryptedCookies = [];

    pageCacheNextRequest();
    $this->flushSession();
    auth()->forgetGuards();
    $this->withBrand($brand);

    $guest = $this->get('/news')->assertOk()->assertHeader('X-Page-Cache', 'miss');
    $guest->assertInertia(fn ($page) => $page->where('auth.user', null));
    expect($guest->getContent())->not->toContain('Owner Orson');
});

it('bypasses the cache for a request carrying the session Store\'s real cookie name, the base name or the brand name', function (): void {
    pageCacheBuildStoreBeforeBrand();
    $brand = $this->withBrand();
    ContentEntry::factory()->published()->create();

    // Warm the cache, so a read would show as a hit.
    $this->get('/news')->assertHeader('X-Page-Cache', 'miss');

    foreach (['konventix-session', Str::slug((string) config('app.name')).'-session', pageCacheSessionCookie($brand)] as $name) {
        pageCacheNextRequest();
        $this->unencryptedCookies = [];
        $this->withUnencryptedCookie($name, 'x')->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
    }

    // And none of them wrote: the guest after them still hits the warm page.
    pageCacheNextRequest();
    $this->unencryptedCookies = [];
    $this->get('/news')->assertHeader('X-Page-Cache', 'hit');
});

it('refuses to store a page that carries a user even when the request was let in', function (): void {
    $this->withBrand();
    $middleware = app(ServeGuestPageCache::class);
    $request = Request::create('/news');
    $request->headers->set('X-Request-ID', 'refused-0001');
    Vite::useCspNonce('refused-nonce');
    $page = fn (string $user): string => '<div data-page=\'{"props":{"auth":{"user":'.$user.'}}}\'></div>';
    $logged = [];
    Log::shouldReceive('warning')->andReturnUsing(function (string $message, array $context = []) use (&$logged): void {
        $logged[] = [$message, $context];
    });

    $answer = fn (string $body) => $middleware->handle($request, fn () => response($body), '120');

    $answer($page('{"id":"01abc","name":"Owner Orson"}'));
    $guest = $answer($page('null'));

    expect($logged)->toHaveCount(1)
        ->and($logged[0][0])->toBe('page_cache.refused_authenticated')
        ->and(json_encode($logged[0][1]))->not->toContain('Orson')
        ->and($guest->headers->get('X-Page-Cache'))->toBe('miss');

    // The refused page was never stored: the next guest answer is the first.
    pageCacheNextRequest();
    expect($middleware->handle($request, fn () => response($page('null')), '120')->headers->get('X-Page-Cache'))->toBe('hit');
});
