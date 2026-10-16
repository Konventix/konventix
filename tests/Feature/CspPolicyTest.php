<?php

declare(strict_types=1);

use App\Http\Security\ContentSecurityPolicy;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Konventix\Platform\Actions\EnsureBrandTheme;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\Operator;

/**
 * #399: the nonce-based, enforced Content-Security-Policy.
 */
beforeEach(function (): void {
    // A running `npm run dev` leaves `public/hot` behind; the policy must not
    // depend on whether the developer's dev server happens to be up.
    app(Vite::class)->useHotFile(sys_get_temp_dir().'/konventix-no-vite-hot-'.getmypid());
});

/**
 * @return array<string, list<string>>
 */
function cspDirectives(string $policy): array
{
    $directives = [];

    foreach (array_filter(array_map('trim', explode(';', $policy))) as $directive) {
        $parts = preg_split('/\s+/', $directive) ?: [];
        $name = (string) array_shift($parts);
        $directives[$name] = $parts;
    }

    return $directives;
}

function cspNonce(string $policy): string
{
    preg_match("/'nonce-([^']+)'/", $policy, $match);

    return $match[1] ?? '';
}

/**
 * Every executable inline script of the HTML (JSON data blocks are not
 * executed and need no nonce): the nonce attribute of each, or null.
 *
 * @return list<string|null>
 */
function inlineScriptNonces(string $html): array
{
    preg_match_all('#<script\b([^>]*)>#i', $html, $tags);

    $nonces = [];

    foreach ($tags[1] as $attributes) {
        if (preg_match('/type="(application\/json|application\/ld\+json)"/i', $attributes) === 1) {
            continue;
        }

        $nonces[] = preg_match('/\bnonce="([^"]*)"/', $attributes, $match) === 1 ? $match[1] : null;
    }

    return $nonces;
}

it('enforces a nonce-based script policy with a default-src on a brand page', function (): void {
    $this->withBrand();

    $response = $this->get('/')->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy');
    $directives = cspDirectives($policy);

    expect($directives['default-src'])->toBe(["'self'"])
        ->and($directives['script-src'])->toContain("'self'", "'wasm-unsafe-eval'")
        ->and($directives['script-src'])->not->toContain("'unsafe-inline'", "'unsafe-eval'", "'strict-dynamic'")
        ->and(cspNonce($policy))->not->toBe('')
        ->and($directives['style-src'])->toBe(["'self'", "'unsafe-inline'"])
        ->and($directives['font-src'])->toBe(["'self'"])
        ->and($directives['img-src'])->toContain("'self'", 'data:', 'blob:')
        ->and($directives['worker-src'])->toBe(["'self'"])
        ->and($directives['manifest-src'])->toBe(["'self'"])
        ->and($directives['frame-src'])->toBe(["'none'"])
        ->and($directives['form-action'])->toBe(["'self'"])
        ->and($directives['frame-ancestors'])->toBe(["'none'"])
        ->and($directives['object-src'])->toBe(["'none'"])
        ->and($directives['base-uri'])->toBe(["'self'"])
        ->and($directives['report-uri'])->toBe(['/csp-report'])
        ->and($directives['report-to'])->toBe(['csp'])
        ->and($directives)->not->toHaveKey('upgrade-insecure-requests');

    $response->assertHeader('Reporting-Endpoints', 'csp="/csp-report"');
});

it('connects to the websocket of the page host and upgrades only secure requests', function (): void {
    $this->withBrand();

    $plain = cspDirectives((string) $this->get('http://localhost/')->headers->get('Content-Security-Policy'));
    $secure = cspDirectives((string) $this->get('https://localhost/')->headers->get('Content-Security-Policy'));

    expect($plain['connect-src'])->toBe(["'self'", 'ws://localhost'])
        ->and($plain)->not->toHaveKey('upgrade-insecure-requests')
        ->and($secure['connect-src'])->toBe(["'self'", 'wss://localhost'])
        ->and($secure)->toHaveKey('upgrade-insecure-requests');
});

it('sends no strict-style report-only header unless its own flag is on', function (): void {
    $this->withBrand();

    $this->get('/')->assertOk()->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('samples the strict-style report-only header when its flag is on', function (): void {
    config(['security.csp.strict_style_report' => true, 'security.csp.strict_style_sample' => 1000000]);
    $this->withBrand();

    $sent = 0;

    for ($i = 0; $i < 5; $i++) {
        $sent += $this->get('/')->headers->has('Content-Security-Policy-Report-Only') ? 1 : 0;
    }

    expect($sent)->toBeLessThan(5);
});

it('also sends a stricter report-only policy without unsafe-inline styles', function (): void {
    config(['security.csp.strict_style_report' => true, 'security.csp.strict_style_sample' => 1]);
    $this->withBrand();

    $response = $this->get('/')->assertOk();
    $enforced = (string) $response->headers->get('Content-Security-Policy');
    $report = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    $strict = cspDirectives($report);

    expect($strict['style-src'])->toBe(["'self'", "'nonce-".cspNonce($enforced)."'"])
        ->and($strict['script-src'])->toBe(cspDirectives($enforced)['script-src']);
});

it('puts the header nonce on every executable inline script of a brand page', function (): void {
    $brand = $this->withBrand();
    $brand->update(['theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff']]);
    app(EnsureBrandTheme::class)->handle($brand);

    $response = $this->get('/')->assertOk();
    $nonce = cspNonce((string) $response->headers->get('Content-Security-Policy'));
    $html = (string) $response->getContent();
    $nonces = inlineScriptNonces($html);

    // The appearance probe, the theme loader and Vite's own tags.
    expect($nonces)->not->toBeEmpty()
        ->and(count($nonces))->toBeGreaterThanOrEqual(2)
        ->and($html)->toContain('bootThemeFromHead(document);')
        ->and(array_unique($nonces))->toBe([$nonce])
        ->and($html)->not->toMatch('/\son(click|error|load)=/i')
        ->and($html)->not->toContain('javascript:');
});

it('mints a different nonce for every request the same application instance serves', function (): void {
    $this->withBrand();

    $first = $this->get('/')->assertOk();
    $second = $this->get('/')->assertOk();

    $one = cspNonce((string) $first->headers->get('Content-Security-Policy'));
    $two = cspNonce((string) $second->headers->get('Content-Security-Policy'));

    expect($one)->not->toBe('')->and($two)->not->toBe($one)
        // The page of the second request carries the second nonce, not a
        // replayed first one (Vite is a singleton under Octane).
        ->and(array_unique(inlineScriptNonces((string) $second->getContent())))->toBe([$two])
        ->and((string) $second->getContent())->not->toContain($one);
});

it('carries the nonce on the operator console shell', function (): void {
    $this->withBrand();

    Operator::factory()->create()->forceFill(['admin_host' => 'admin.csp.test'])->save();

    $response = $this->get('http://admin.csp.test/login')->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy');

    expect(cspDirectives($policy)['script-src'])->toContain("'self'")
        ->and(array_unique(inlineScriptNonces((string) $response->getContent())))->toBe([cspNonce($policy)]);
});

it('carries the nonce on the cart and checkout shell', function (): void {
    $this->withBrand();
    $this->activateModule('commerce');

    $response = $this->get('/cart');
    $policy = (string) $response->headers->get('Content-Security-Policy');

    expect($response->getStatusCode())->toBeIn([200, 302])
        ->and(cspNonce($policy))->not->toBe('');

    if ($response->getStatusCode() === 200) {
        expect(array_unique(inlineScriptNonces((string) $response->getContent())))->toBe([cspNonce($policy)]);
    }
});

it('carries the nonce on the door app shell and allows its wasm decoder', function (): void {
    $this->withBrand();

    $response = $this->get('/entrance')->assertOk();
    $policy = (string) $response->headers->get('Content-Security-Policy');
    $nonces = inlineScriptNonces((string) $response->getContent());

    expect(cspDirectives($policy)['script-src'])->toContain("'wasm-unsafe-eval'")
        ->and(cspDirectives($policy)['worker-src'])->toBe(["'self'"])
        ->and(array_unique($nonces))->toBe([cspNonce($policy)]);
});

it('gives JSON answers a policy that loads nothing', function (): void {
    $this->withBrand();

    $this->postJson(route('api.commerce.webhooks.stripe'), [])
        ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'")
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('allows images from any https host and nothing else beyond the named origins', function (): void {
    $this->withBrand();

    $directives = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['img-src'])->toContain('https:', "'self'", 'data:', 'blob:')
        ->and($directives['media-src'])->not->toContain('https:')
        ->and($directives['script-src'])->not->toContain('https:');
});

it('gives non-HTML responses the minimal policy without looking up media origins', function (): void {
    $this->withBrand();
    Route::get('/csp-test-binary', fn () => response('png-bytes', 200, ['Content-Type' => 'image/png']));
    Route::get('/csp-test-stream', fn () => response()->streamDownload(static function (): void {
        echo 'pdf';
    }, 'a.pdf', ['Content-Type' => 'application/pdf']));

    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->get('/csp-test-binary')->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
    $this->get('/csp-test-stream')->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'brand_storage_settings')))->toBeEmpty();

    // An HTML page still gets the document policy.
    expect((string) $this->get('/')->headers->get('Content-Security-Policy'))->toContain("script-src 'self'");
});

it('keeps the vendor dashboards on the carve-out policy', function (): void {
    $this->get('/'.trim((string) config('pulse.path'), '/'))
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
});

it('adds the dev server origins only while Vite runs hot', function (): void {
    $hot = tempnam(sys_get_temp_dir(), 'vite-hot');
    file_put_contents($hot, "http://localhost:5173\n");
    app(Vite::class)->useHotFile($hot);
    config(['security.csp.dev_reverb' => ['host' => 'localhost', 'port' => '8080', 'scheme' => 'http']]);

    $this->withBrand();

    $directives = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    unlink($hot);

    expect($directives['script-src'])->toContain('http://localhost:5173')
        ->and($directives['style-src'])->toContain('http://localhost:5173')
        ->and($directives['font-src'])->toContain('http://localhost:5173')
        ->and($directives['connect-src'])->toContain('http://localhost:5173', 'ws://localhost:5173', 'ws://localhost:8080');

    $this->get('/')->assertOk();
});

it('names the local Reverb endpoint even when Vite is not running hot, but never outside local', function (): void {
    config(['security.csp.dev_reverb' => ['host' => 'localhost', 'port' => '8080', 'scheme' => 'http'], 'app.debug' => false]);
    $this->withBrand();

    app()->detectEnvironment(fn (): string => 'local');
    $local = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    app()->detectEnvironment(fn (): string => 'production');
    $production = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    expect($local['connect-src'])->toContain('ws://localhost:8080')
        ->and($local['connect-src'])->not->toContain('ws://localhost:5173')
        ->and($production['connect-src'])->not->toContain('ws://localhost:8080');
});

it('names no dev origin when Vite is not running', function (): void {
    $this->withBrand();

    expect((string) $this->get('/')->headers->get('Content-Security-Policy'))->not->toContain('5173');
});

it('reports only, keeping the old base policy enforced, in report-only mode', function (): void {
    config(['security.csp.mode' => 'report-only']);
    $this->withBrand();

    $response = $this->get('/')->assertOk();

    expect($response->headers->get('Content-Security-Policy'))
        ->toBe("frame-ancestors 'none'; object-src 'none'; base-uri 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'")
        ->and(cspDirectives((string) $response->headers->get('Content-Security-Policy-Report-Only')))->toHaveKey('script-src');
});

it('sends only the old base policy when switched off', function (): void {
    config(['security.csp.mode' => 'off']);
    $this->withBrand();

    $response = $this->get('/')->assertOk();

    expect($response->headers->get('Content-Security-Policy'))
        ->toBe("frame-ancestors 'none'; object-src 'none'; base-uri 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'");
    $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

it('appends operator-configured sources to their directive only', function (): void {
    config(['security.csp.extra.script' => 'https://stats.example.org evil;default-src']);
    $this->withBrand();

    $directives = cspDirectives((string) $this->get('/')->headers->get('Content-Security-Policy'));

    expect($directives['script-src'])->toContain('https://stats.example.org')
        ->and($directives['script-src'])->not->toContain('evil;default-src')
        ->and($directives['img-src'])->not->toContain('https://stats.example.org');
});

it("names the brand's own CDN origin as an image and media source on its host", function (): void {
    $other = Brand::factory()->withDomain('other.csp.test')->create();
    BrandStorageSetting::factory()->create(['brand_id' => $other->getKey(), 'url' => 'https://cdn.other.example:8443/media', 'public_direct' => true]);
    $own = $this->withBrand();
    BrandStorageSetting::factory()->create(['brand_id' => $own->getKey(), 'url' => 'https://cdn.own.example/media', 'public_direct' => true]);

    $directives = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['img-src'])->toContain('https://cdn.own.example')
        ->and($directives['media-src'])->toContain('https://cdn.own.example')
        ->and($directives['img-src'])->not->toContain('https://cdn.other.example:8443');
});

it('names the deployment media disk origin when it is a foreign CDN', function (): void {
    config(['filesystems.disks.media.url' => 'https://media.deploy.example/storage/media']);
    $this->withBrand();

    $directives = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['img-src'])->toContain('https://media.deploy.example');
});

it('never names a loopback media origin outside local development', function (): void {
    config(['filesystems.disks.media.url' => 'http://localhost/storage/media']);
    $this->withBrand();

    $directives = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['img-src'])->not->toContain('http://localhost')
        ->and($directives['media-src'])->not->toContain('http://localhost');
});

it('derives the bucket origin of a public-direct S3 media disk that has no url', function (): void {
    config([
        'filesystems.media_disk' => 'media_s3',
        'filesystems.disks.media_s3.url' => null,
        'filesystems.disks.media_s3.public_direct' => true,
        'filesystems.disks.media_s3.bucket' => 'kx-media',
        'filesystems.disks.media_s3.endpoint' => 'https://objects.example.org:9000',
        'filesystems.disks.media_s3.use_path_style_endpoint' => false,
    ]);
    $this->withBrand();

    $virtual = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    app()->forgetScopedInstances();
    config(['filesystems.disks.media_s3.use_path_style_endpoint' => true]);
    $path = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    app()->forgetScopedInstances();
    config(['filesystems.disks.media_s3.public_direct' => false]);
    $private = cspDirectives((string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy'));

    expect($virtual['img-src'])->toContain('https://kx-media.objects.example.org:9000')
        ->and($virtual['media-src'])->toContain('https://kx-media.objects.example.org:9000')
        ->and($path['img-src'])->toContain('https://objects.example.org:9000')
        ->and($private['img-src'])->not->toContain('https://objects.example.org:9000');
});

it('names the media origins of every brand the console may reach', function (): void {
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.csp-media.test'])->save();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    BrandStorageSetting::factory()->create(['brand_id' => $a->getKey(), 'url' => 'https://cdn-a.example/m', 'public_direct' => true]);
    BrandStorageSetting::factory()->create(['brand_id' => $b->getKey(), 'url' => 'https://cdn-b.example/m', 'public_direct' => true]);
    $this->withBrand();

    $directives = cspDirectives((string) $this->get('http://admin.csp-media.test/login')->assertOk()->headers->get('Content-Security-Policy'));

    expect($directives['img-src'])->toContain('https://cdn-a.example', 'https://cdn-b.example');
});

it('builds the document policy as a pure function of its inputs', function (): void {
    $policy = (new ContentSecurityPolicy('abc', true, 'shop.example', ['https://cdn.example']))->document();

    expect($policy)->toContain("script-src 'self' 'nonce-abc' 'wasm-unsafe-eval' 'report-sample'")
        ->toContain('img-src \'self\' data: blob: https: https://cdn.example')
        ->toContain('connect-src \'self\' wss://shop.example')
        ->toContain('upgrade-insecure-requests');
});

/*
 * The /csp-report endpoint: a browser posts these on its own.
 */
it('accepts a legacy csp report without a csrf token and logs the directive, urls and sample', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
        'csp-report' => [
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.example/x.js?token=secret',
            'document-uri' => 'https://shop.example/orders/1?email=a@b.de#frag',
            'original-policy' => 'default-src self',
            'script-sample' => 'alert(document.cookie)',
        ],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp.violation', [
        'disposition' => null,
        'directive' => 'script-src-elem',
        'blocked_uri' => 'https://evil.example/x.js',
        'document_uri' => 'https://shop.example/orders/1',
        'sample' => 'alert(document.cookie)',
        'source_file' => null,
    ]);
});

it('accepts a Reporting API payload', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode([
        ['type' => 'csp-violation', 'url' => 'https://shop.example/', 'body' => [
            'effectiveDirective' => 'img-src',
            'disposition' => 'enforce',
            'blockedURL' => 'https://cdn.example/a.png?x=1',
            'documentURL' => 'https://shop.example/',
        ]],
        ['type' => 'deprecation', 'body' => ['id' => 'x']],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp.violation', [
        'disposition' => 'enforce',
        'directive' => 'img-src',
        'blocked_uri' => 'https://cdn.example/a.png',
        'document_uri' => 'https://shop.example/',
        'sample' => null,
        'source_file' => null,
    ]);
});

it('asks browsers for a sample of blocked scripts', function (): void {
    $policy = (new ContentSecurityPolicy('abc', true, 'shop.example'))->document();

    expect(cspDirectives($policy)['script-src'])->toContain("'report-sample'");
});

it('logs the sample and the source file of a reporting api report', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode([
        ['type' => 'csp-violation', 'body' => [
            'effectiveDirective' => 'script-src',
            'blockedURL' => 'inline',
            'documentURL' => 'https://shop.example/',
            'sample' => "var x =\n1;",
            'sourceFile' => 'https://shop.example/assets/app.js?v=3',
        ]],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp.violation', Mockery::subset([
        'sample' => 'var x =1;',
        'source_file' => 'https://shop.example/assets/app.js',
    ]));
});

it('logs a report from a browser extension at info, not warning', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
        'csp-report' => ['effective-directive' => 'script-src', 'blocked-uri' => 'inline', 'source-file' => 'Chrome-Extension://abc/inject.js', 'document-uri' => 'https://shop.example/'],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('info')->with('csp.violation', Mockery::subset(['origin' => 'extension']));
    Log::shouldNotHaveReceived('warning');
});

it('treats an extension blocked-uri as extension noise', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode([
        ['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'script-src', 'blockedURL' => 'moz-extension://x/y.js', 'documentURL' => 'https://shop.example/']],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('info')->with('csp.violation', Mockery::subset(['origin' => 'extension']));
    Log::shouldNotHaveReceived('warning');
});

it('treats a bare chromium extension scheme as extension noise', function (string $contentType, array|string $payload): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => $contentType], json_encode($payload, JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('info')->with('csp.violation', Mockery::subset(['origin' => 'extension']));
    Log::shouldNotHaveReceived('warning');
})->with([
    'legacy' => ['application/csp-report', ['csp-report' => ['effective-directive' => 'script-src', 'blocked-uri' => 'inline', 'source-file' => 'chrome-extension', 'document-uri' => 'https://shop.example/']]],
    'reporting api' => ['application/reports+json', [['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'script-src', 'blockedURL' => 'inline', 'sourceFile' => 'chrome-extension', 'documentURL' => 'https://shop.example/']]]],
    'safari web' => ['application/csp-report', ['csp-report' => ['effective-directive' => 'script-src', 'blocked-uri' => 'safari-web-extension://x/y.js', 'document-uri' => 'https://shop.example/']]],
]);

it('keeps an inline violation without an extension url a warning', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
        'csp-report' => ['effective-directive' => 'script-src', 'blocked-uri' => 'inline', 'source-file' => 'https://shop.example/', 'document-uri' => 'https://shop.example/'],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp.violation', Mockery::on(fn (array $context): bool => ! array_key_exists('origin', $context)));
    Log::shouldNotHaveReceived('info', ['csp.violation', Mockery::any()]);
});

it('answers 204 to garbage without logging', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], 'not json')->assertNoContent();

    Log::shouldNotHaveReceived('warning');
});

it('refuses a report larger than 16 KB', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], str_repeat('a', 16 * 1024 + 1))
        ->assertStatus(413);

    Log::shouldNotHaveReceived('warning');
});

it('throttles the report endpoint, keeping enforced blocks apart from report-only measurements', function (): void {
    RateLimiter::clear('csp-report:report:127.0.0.1');
    RateLimiter::clear('csp-report:enforce:127.0.0.1');
    $post = fn (string $disposition): int => $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode(['csp-report' => ['disposition' => $disposition]], JSON_THROW_ON_ERROR))->getStatusCode();

    $reports = [];

    for ($i = 0; $i < 31; $i++) {
        $reports[] = $post('report');
    }

    // The measurements ran into their own cap ...
    expect(array_slice($reports, 0, 30))->each->toBe(204)
        ->and($reports[30])->toBe(429)
        // ... and the enforced policy's block from the same address still gets through.
        ->and($post('enforce'))->toBe(204);

    $enforce = [];

    for ($i = 0; $i < 300; $i++) {
        $enforce[] = $post('enforce');
    }

    expect($enforce[299])->toBe(429);
});

it('logs the disposition so an enforced block is not mistaken for a measurement', function (): void {
    Log::spy();

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
        'csp-report' => ['effective-directive' => 'style-src-elem', 'disposition' => 'report', 'blocked-uri' => 'inline', 'document-uri' => 'https://shop.example/'],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp.violation', Mockery::subset(['disposition' => 'report']));
});

/*
 * A source guard: a new inline <script> without a nonce would be blocked by
 * the enforced policy, silently, in production only.
 */
it('has no inline script without a nonce in any view', function (): void {
    $roots = array_merge(['resources/views'], glob(base_path('app-modules/*/resources/views'), GLOB_ONLYDIR) ?: []);
    $offenders = [];

    foreach ($roots as $root) {
        $dir = str_starts_with($root, '/') ? $root : base_path($root);

        if (! is_dir($dir)) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! str_ends_with((string) $file, '.blade.php')) {
                continue;
            }

            preg_match_all('/<script\b([^>]*)>/i', (string) file_get_contents((string) $file), $tags);

            foreach ($tags[1] as $attributes) {
                $isData = preg_match('/type="(application\/json|application\/ld\+json)"/i', $attributes) === 1;
                $hasSrc = preg_match('/\bsrc=/i', $attributes) === 1;

                if (! $isData && ! $hasSrc && ! str_contains($attributes, 'nonce=')) {
                    $offenders[] = str_replace(base_path().'/', '', (string) $file);
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('never logs a token carried in a path', function (): void {
    Log::spy();
    $token = 'AbCdEf0123456789AbCdEf0123456789AbCdEf01';

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], json_encode([
        'csp-report' => [
            'effective-directive' => "img-src\nFAKE",
            'blocked-uri' => "https://user:pw@pay.example/pay/{$token}/x?s=1",
            'document-uri' => "https://shop.example/privacy/request/{$token}",
        ],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Log::shouldHaveReceived('warning')->once()->with('csp.violation', [
        'disposition' => null,
        'directive' => 'img-srcFAKE',
        'blocked_uri' => 'https://pay.example/pay/:id/x',
        'document_uri' => 'https://shop.example/privacy/request/:id',
        'sample' => null,
        'source_file' => null,
    ]);
});

it('processes at most five reports per body', function (): void {
    Log::spy();
    $entry = ['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'img-src']];

    $this->call('POST', '/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/reports+json'], json_encode(array_fill(0, 9, $entry), JSON_THROW_ON_ERROR))
        ->assertNoContent();

    Log::shouldHaveReceived('warning')->times(5);
});
