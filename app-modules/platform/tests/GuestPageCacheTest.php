<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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
        ->not->toContain(GuestPageCache::NONCE)
        ->not->toContain(GuestPageCache::CORRELATION)
        ->toContain('"correlationId":"second-request-0002"')
        ->not->toContain('first-request-0001')
        // The global middleware still dresses a hit.
        ->and($second->headers->get('X-Request-ID'))->toBe('second-request-0002')
        ->and($second->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($second->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('answers a hit before any session starts, with no query beyond resolving the brand', function (): void {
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

    // ResolveBrand's own read of the brand by primary key (its host map is
    // in the brand cache); nothing behind it ran — no session, no content.
    expect($queries)->toHaveCount(1)
        ->and($queries[0])->toContain('"brands"')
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

    $first = $this->get('/pages/contact')->assertOk()->assertHeaderMissing('X-Page-Cache');
    expect($first->headers->hasCacheControlDirective('private'))->toBeTrue();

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
    $version = (string) app(HandleInertiaRequests::class)->version(Request::create('/news'));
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

it('computes the asset version Inertia compares', function (): void {
    $request = Request::create('/news');

    expect(app(GuestPageCache::class)->assetVersion($request))
        ->toBe((string) app(HandleInertiaRequests::class)->version($request));
});

it('caches only allowlisted query parameters', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create();

    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'miss');
    pageCacheNextRequest();
    $this->get('/news?page=2')->assertHeader('X-Page-Cache', 'hit');

    pageCacheNextRequest();
    $this->get('/news?utm_source=x')->assertOk()->assertHeaderMissing('X-Page-Cache');
    pageCacheNextRequest();
    $this->get('/news?page=abc')->assertOk()->assertHeaderMissing('X-Page-Cache');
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

it('opts in the public pages and none of the forms, the shop, the cart or the account', function (): void {
    $optedIn = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => in_array('guest-page-cache', $route->gatherMiddleware(), true))
        ->map(fn ($route): ?string => $route->getName())
        ->sort()
        ->values()
        ->all();

    expect($optedIn)->toBe([
        'agenda.programme',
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
        'gallery.index',
        'gallery.show',
        'home',
        'home.plain',
        'platform.pages.show',
        'policies.show',
        'support.known-issues',
        'venue.show',
    ]);
});
