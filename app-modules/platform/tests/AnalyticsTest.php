<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Analytics\AnalyticsGoals;
use Konventix\Platform\Analytics\AnalyticsSettings;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Plausible per brand (#90, D-ANA-01..03, ADR-0101): the switches, the relay on
 * the brand's own host, the shared prop and the brand setting. The URL masking
 * has its own guard (`AnalyticsMaskingTest`).
 */
const ANALYTICS_SCRIPT_ID = 'pa-TestSiteId123456';
const ANALYTICS_TRACKER = '!function(){var i={endpoint:"https://plausible.test/api/event",domain:"sxlan.test"};window.plausible=1}();';

/** Instance on, brand with a site: the state production runs in. */
function analyticsOn(?string $scriptId = ANALYTICS_SCRIPT_ID, ?Brand $brand = null): Brand
{
    config(['services.plausible.url' => 'https://plausible.test', 'services.plausible.enabled' => true]);

    $brand ??= test()->withBrand();
    $brand->forceFill(['analytics_script_id' => $scriptId])->save();
    app(BrandContext::class)->set($brand->refresh());

    return $brand;
}

function analyticsFakeInstance(): void
{
    Http::fake([
        'plausible.test/js/*' => Http::response(ANALYTICS_TRACKER, 200, ['Set-Cookie' => 'x=1']),
        'plausible.test/api/event' => Http::response('ok', 202),
    ]);
}

// -- The switches ------------------------------------------------------------

it('is off without an instance url, and on a production instance by default', function (): void {
    $brand = Brand::factory()->create(['analytics_script_id' => ANALYTICS_SCRIPT_ID]);
    $settings = app(AnalyticsSettings::class);

    config(['services.plausible.url' => null, 'services.plausible.enabled' => true]);
    expect($settings->scriptIdFor($brand))->toBeNull();

    config(['services.plausible.url' => 'https://plausible.test', 'services.plausible.enabled' => null, 'app.env' => 'production']);
    expect($settings->scriptIdFor($brand))->toBe(ANALYTICS_SCRIPT_ID);
});

it('stays off on staging and development even with a restored production database, until switched on', function (): void {
    $brand = Brand::factory()->create(['analytics_script_id' => ANALYTICS_SCRIPT_ID]);
    $settings = app(AnalyticsSettings::class);
    config(['services.plausible.url' => 'https://plausible.test', 'services.plausible.enabled' => null]);

    foreach (['staging', 'local', 'testing', 'undeclared'] as $environment) {
        config(['app.env' => $environment]);
        expect($settings->scriptIdFor($brand))->toBeNull();
    }

    config(['app.env' => 'staging', 'services.plausible.enabled' => 'true']);
    expect($settings->scriptIdFor($brand))->toBe(ANALYTICS_SCRIPT_ID);

    config(['app.env' => 'production', 'services.plausible.enabled' => 'false']);
    expect($settings->scriptIdFor($brand))->toBeNull();
});

it('is off for a brand without a valid script id', function (): void {
    config(['services.plausible.url' => 'https://plausible.test', 'services.plausible.enabled' => true]);
    $settings = app(AnalyticsSettings::class);

    expect($settings->scriptIdFor(Brand::factory()->create(['analytics_script_id' => null])))->toBeNull()
        ->and($settings->scriptIdFor(Brand::factory()->create(['analytics_script_id' => '../etc/passwd'])))->toBeNull()
        ->and($settings->scriptIdFor(null))->toBeNull();
});

// -- The relay -----------------------------------------------------------------

it('answers 404 on both relay routes while analytics is off', function (): void {
    config(['services.plausible.url' => null]);
    $this->withBrand();
    Http::fake();

    $this->get('/site/s.js')->assertNotFound();
    $this->postJson('/site/e', ['n' => 'pageview'])->assertNotFound();

    analyticsOn(null);
    $this->get('/site/s.js')->assertNotFound();
    $this->post('/site/e', [])->assertNotFound();
    Http::assertNothingSent();
});

it('serves the tracker from the instance, cached, as javascript, with no cookie and no session', function (): void {
    analyticsOn();
    analyticsFakeInstance();

    $first = $this->get('/site/s.js');
    $first->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
        ->assertHeaderMissing('Set-Cookie');
    expect($first->headers->get('Cache-Control'))->toContain('public')->not->toContain('no-store')
        ->and($first->getContent())->toBe(ANALYTICS_TRACKER);

    $this->get('/site/s.js')->assertOk();

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://plausible.test/js/'.ANALYTICS_SCRIPT_ID.'.js');
});

it('serves the stale copy when the instance is down and 502 when it never had one', function (): void {
    analyticsOn();
    Http::fake(['plausible.test/*' => Http::response('', 500)]);

    $this->get('/site/s.js')->assertStatus(502);

    Cache::put('analytics:script:'.ANALYTICS_SCRIPT_ID, ['body' => ANALYTICS_TRACKER, 'at' => time() - 90000], 600000);
    $this->get('/site/s.js')->assertOk();
    expect($this->get('/site/s.js')->getContent())->toBe(ANALYTICS_TRACKER);
});

it('forwards an event with the visitor\'s address and user agent, pinned to the brand\'s site', function (): void {
    analyticsOn();
    analyticsFakeInstance();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'TestBrowser/1.0'])
        ->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode([
            'n' => 'pageview',
            'u' => 'https://localhost/events/summer-lan?utm_source=mail&token=SECRET#frag',
            'd' => 'another-site.example',
            'r' => 'https://example.org/',
            'junk' => 'dropped',
            'p' => ['event' => 'summer-lan'],
        ]))
        ->assertStatus(202)
        ->assertHeaderMissing('Set-Cookie');

    Http::assertSent(function ($request): bool {
        if ($request->url() !== 'https://plausible.test/api/event') {
            return false;
        }

        return $request->hasHeader('User-Agent', 'TestBrowser/1.0')
            && $request->hasHeader('X-Forwarded-For', '203.0.113.7')
            && $request['d'] === 'sxlan.test'
            && $request['u'] === 'https://localhost/events/summer-lan?utm_source=mail'
            && $request['p'] === ['event' => 'summer-lan']
            && ! isset($request['junk']);
    });
});

it('refuses an oversized body, one that is not json and one with no event name, and sends nothing', function (): void {
    analyticsOn();
    analyticsFakeInstance();

    $this->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain'], str_repeat('x', 5000))->assertStatus(413);
    $this->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'not json')->assertStatus(502);
    $this->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['u' => 'https://localhost/']))->assertStatus(502);
    $this->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['n' => 'x', 'u' => 'javascript:alert(1)']))->assertStatus(502);

    Http::assertNothingSent();
});

it('limits the event relay per address', function (): void {
    analyticsOn();
    analyticsFakeInstance();
    $body = json_encode(['n' => 'pageview', 'u' => 'https://localhost/']);

    for ($i = 0; $i < 601; $i++) {
        $status = $this->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body)->getStatusCode();

        if ($status === 429) {
            break;
        }
    }

    expect($status)->toBe(429);
    $this->call('POST', '/site/e', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '198.51.100.9'], $body)->assertStatus(202);
});

it('does not answer on the console host', function (): void {
    analyticsOn();
    analyticsConsoleAdmin();
    Http::fake();

    $this->get('http://admin.analytics-console.test/site/s.js')->assertNotFound();
    $this->post('http://admin.analytics-console.test/site/e', [])->assertNotFound();
    Http::assertNothingSent();
});

// -- The page --------------------------------------------------------------------

it('shares the masked path and renders the tracker tag only when analytics is on', function (): void {
    $this->withBrand();
    config(['services.plausible.url' => null]);

    $this->get('/')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics', null))
        ->assertDontSee('/site/s.js', false);

    analyticsOn();

    $response = $this->get('/');
    $response->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics.path', '/')->where('analytics.goals', [])->where('analytics.events', []));
    expect($response->getContent())->toContain('<script defer src="/site/s.js" nonce="');
});

it('never shares analytics on the console', function (): void {
    analyticsOn();
    [, $admin] = analyticsConsoleAdmin();

    $this->actingAs($admin)->get('http://admin.analytics-console.test/admin')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('analytics', null))
        ->assertDontSee('/site/s.js', false);
});

it('hands out a queued goal exactly once and counts a purchase once per order', function (): void {
    analyticsOn();
    $goals = app(AnalyticsGoals::class);

    // A visitor who began a checkout in this session, and an order paid after.
    session()->put('analytics.checkout_at', time() - 30);
    $goals->purchaseCompleted('01HORDER0000000000000000AA', time(), '24.50', 'EUR');
    $goals->purchaseCompleted('01HORDER0000000000000000AA', time(), '24.50', 'EUR');

    $events = $goals->pull();
    expect($events)->toHaveCount(1)
        ->and($events[0]->name)->toBe('Purchase completed')
        ->and($events[0]->revenue?->amount)->toBe('24.50')
        ->and($events[0]->revenue?->currency)->toBe('EUR')
        ->and($goals->pull())->toBe([]);
});

it('does not count a purchase for an order opened outside the buyer\'s own checkout', function (): void {
    analyticsOn();
    $goals = app(AnalyticsGoals::class);

    // No checkout began in this session (the mail link, a bookmark).
    $goals->purchaseCompleted('01HORDER0000000000000000BB', time(), '24.50', 'EUR');
    // A checkout began, but the order was paid before it (an old order).
    session()->put('analytics.checkout_at', time());
    $goals->purchaseCompleted('01HORDER0000000000000000CC', time() - 86400, '24.50', 'EUR');

    expect($goals->pull())->toBe([]);
});

it('queues nothing while analytics is off', function (): void {
    config(['services.plausible.url' => null]);
    $this->withBrand();
    $goals = app(AnalyticsGoals::class);

    $goals->flash(AnalyticsGoals::SEAT_CHOSEN);

    expect($goals->pull())->toBe([]);
});

// -- The brand setting ---------------------------------------------------------------

/** @return array{0: Operator, 1: User} */
function analyticsConsoleAdmin(array $permissions = ['platform.access-admin', 'platform.view-brands', 'platform.manage-brands']): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.analytics-console.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Analytics Editor', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);
    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

it('saves the brand\'s tracker id through the Action and audits it', function (): void {
    config(['services.plausible.url' => 'https://plausible.test']);
    [, $admin] = analyticsConsoleAdmin();
    $brand = Brand::factory()->create();
    $brand->domains()->create(['host' => 'analytics-save.test', 'is_primary' => true]);

    $this->actingAs($admin)
        ->put('http://admin.analytics-console.test/admin/brands/'.$brand->getKey().'/analytics', ['scriptId' => ANALYTICS_SCRIPT_ID])
        ->assertRedirect();

    expect($brand->refresh()->analytics_script_id)->toBe(ANALYTICS_SCRIPT_ID);
    $entry = DB::table('audit_log_entries')->where('action', 'platform.brand-analytics-saved')->sole();
    expect($entry->subject_id)->toBe($brand->getKey());

    $this->actingAs($admin)
        ->put('http://admin.analytics-console.test/admin/brands/'.$brand->getKey().'/analytics', ['scriptId' => ''])
        ->assertRedirect();
    expect($brand->refresh()->analytics_script_id)->toBeNull();
});

it('refuses a malformed id, and any id where the installation has no instance', function (): void {
    [, $admin] = analyticsConsoleAdmin();
    $brand = Brand::factory()->create();
    $url = 'http://admin.analytics-console.test/admin/brands/'.$brand->getKey().'/analytics';

    config(['services.plausible.url' => 'https://plausible.test']);
    $this->actingAs($admin)->put($url, ['scriptId' => '../x'])->assertSessionHasErrors('scriptId');

    config(['services.plausible.url' => null]);
    $this->actingAs($admin)->put($url, ['scriptId' => ANALYTICS_SCRIPT_ID])->assertSessionHasErrors('scriptId');

    expect($brand->refresh()->analytics_script_id)->toBeNull();
});

it('refuses the brand setting without the brand-settings right', function (): void {
    config(['services.plausible.url' => 'https://plausible.test']);
    [, $admin] = analyticsConsoleAdmin(['platform.access-admin', 'platform.view-brands']);
    $brand = Brand::factory()->create();

    $this->actingAs($admin)
        ->put('http://admin.analytics-console.test/admin/brands/'.$brand->getKey().'/analytics', ['scriptId' => ANALYTICS_SCRIPT_ID])
        ->assertForbidden();

    expect($brand->refresh()->analytics_script_id)->toBeNull();
    expect(DB::table('audit_log_entries')->where('action', 'platform.brand-analytics-saved')->count())->toBe(0);
});

it('offers the card on the brand page only where the instance is configured and the viewer may save', function (): void {
    [, $admin] = analyticsConsoleAdmin();
    $brand = Brand::factory()->create();
    $edit = 'http://admin.analytics-console.test/admin/brands/'.$brand->getKey().'/edit';
    $components = fn (AssertableInertia $page): array => collect($page->toArray()['props']['settingsCards'])->pluck('component')->all();

    config(['services.plausible.url' => null]);
    $this->actingAs($admin)->get($edit)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => expect($components($page))->not->toContain('platform/admin/BrandAnalyticsCard'));

    config(['services.plausible.url' => 'https://plausible.test']);
    $this->actingAs($admin)->get($edit)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => expect($components($page))->toContain('platform/admin/BrandAnalyticsCard'));
});
