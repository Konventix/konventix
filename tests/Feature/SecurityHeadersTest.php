<?php

declare(strict_types=1);

use Illuminate\Foundation\Vite;
use Konventix\Platform\Models\Operator;

/**
 * #251: the application sends its own security response headers rather than
 * relying on whatever the ingress controller happens to add. The middleware
 * is global, not `web`-only, because the surfaces that need it most sit
 * outside that group: the unauthenticated media route (#252), the PSP
 * webhooks and the health endpoints.
 *
 * A full script CSP is deliberately out of scope — `resources/views/app.blade.php`
 * carries two inline scripts (the appearance probe and the theme loader, ADR-0074),
 * so `script-src` needs nonce work that is its own piece. What ships here is
 * the part that needs no nonce: framing, plugins and base URI.
 */
$expectedHeaders = [
    'X-Content-Type-Options' => 'nosniff',
    'Referrer-Policy' => 'strict-origin-when-cross-origin',
    'X-Frame-Options' => 'DENY',
    'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=(), payment=()',
    'Content-Security-Policy' => "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; style-src 'self' 'unsafe-inline'; font-src 'self'",
];

// A running `npm run dev` leaves `public/hot` behind; the policy must not
// depend on whether the developer's dev server happens to be up.
beforeEach(function (): void {
    app(Vite::class)->useHotFile(sys_get_temp_dir().'/konventix-no-vite-hot-'.getmypid());
});

it('sends the security headers on a public brand page', function () use ($expectedHeaders): void {
    $this->withBrand();

    $response = $this->get('/')->assertOk();

    foreach ($expectedHeaders as $header => $value) {
        $response->assertHeader($header, $value);
    }
});

it('sends the security headers on the operator console', function () use ($expectedHeaders): void {
    $this->withBrand();

    Operator::factory()->create()->forceFill(['admin_host' => 'admin.headers.test'])->save();

    // Unauthenticated, so this redirects to login — the headers are set by a
    // global middleware and therefore ride on the redirect too.
    $response = $this->get('http://admin.headers.test/admin');

    foreach ($expectedHeaders as $header => $value) {
        $response->assertHeader($header, $value);
    }
});

/**
 * The stateless `api` surface carries neither session nor CSRF middleware, so
 * a header appended to the `web` group alone would never reach it.
 */
it('sends the security headers on the psp webhook route', function () use ($expectedHeaders): void {
    $this->withBrand();

    // No signature, so the handler rejects it — the headers are on the way
    // out regardless of what the controller decided.
    $response = $this->postJson(route('api.commerce.webhooks.stripe'), []);

    foreach ($expectedHeaders as $header => $value) {
        $response->assertHeader($header, $value);
    }
});

it('sends the security headers on the health endpoint outside every group', function () use ($expectedHeaders): void {
    $response = $this->get('/up');

    foreach ($expectedHeaders as $header => $value) {
        $response->assertHeader($header, $value);
    }
});

/**
 * HSTS is the one header that must not be sent unconditionally: a browser
 * that receives it over plain HTTP is told to pin a scheme the local
 * development stack does not serve.
 */
it('sends hsts only when the request arrived over tls', function (): void {
    $this->withBrand();

    $this->get('http://localhost/')->assertOk()
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('sends hsts on a secure request', function (): void {
    $this->withBrand();

    $this->get('https://localhost/')->assertOk()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

/**
 * The door scanner needs the camera: a `camera=()` policy made Chrome refuse
 * getUserMedia on /entrance ("camera is not allowed in this document").
 */
it('lets the entrance client use the camera on its own origin', function (): void {
    $this->withBrand();

    $this->get('/entrance')->assertOk()
        ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=(), payment=()');
});

/**
 * D-THM-12 as built (plan "Resolved" 2): theme stylesheets and theme fonts
 * are served by the application itself, so no foreign origin — no bucket,
 * no font service — is ever a style or font source.
 */
it('names only the application itself as a source of stylesheets and fonts', function (): void {
    $this->withBrand();

    $policy = (string) $this->get('/')->assertOk()->headers->get('Content-Security-Policy');

    expect($policy)->toContain("style-src 'self' 'unsafe-inline'")
        ->toContain("font-src 'self'")
        ->not->toContain('http://')
        ->not->toContain('https://');
});

it('adds the Vite dev server while it runs', function (): void {
    $hot = tempnam(sys_get_temp_dir(), 'vite-hot');
    file_put_contents($hot, "http://localhost:5173\n");
    app(Vite::class)->useHotFile($hot);

    $this->withBrand();

    $this->get('/')->assertOk()->assertHeader(
        'Content-Security-Policy',
        "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; style-src 'self' http://localhost:5173 'unsafe-inline'; font-src 'self' http://localhost:5173",
    );

    unlink($hot);
});

it('leaves the vendor dashboards without style and font sources', function (): void {
    $response = $this->get('/'.trim((string) config('pulse.path'), '/'));

    $response->assertHeader('Content-Security-Policy', "frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
});

it('lets the health page load its web font like the vendor dashboards', function (): void {
    $response = $this->get('/admin/health');

    expect($response->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'none'; object-src 'none'; base-uri 'self'");
});
