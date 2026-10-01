<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the application's own security headers on every response (#251).
 *
 * Global rather than `web`, because the surfaces that need these most are the
 * ones outside that group: the unauthenticated media route (#252), the three
 * PSP webhooks and the health endpoints. A header set by the ingress
 * controller is not the application's — a change of ingress class takes it
 * away silently, and nothing in this repository notices (audit N1).
 *
 * The boundary is PHP: everything the web server answers by itself —
 * `public/` with the Vite bundle in it, and `public/storage/*` for a
 * `public_direct` media disk (#252) — never enters this pipeline and carries
 * none of these headers. Closing that needs a Caddyfile the repository does
 * not have yet, and is its own piece of work.
 *
 * What is deliberately NOT here is a `script-src`. `resources/views/app.blade.php`
 * renders two inline blocks — the appearance probe and the theme loader
 * (ADR-0074) that run before the CSS loads — and Vite serves its dev client from a
 * second origin, so a script policy needs per-request nonces threaded through
 * Blade, Inertia and the Vite tag helper. That is its own piece of work; the
 * directives below need none of it and already close the framing, plugin and
 * base-URI holes.
 */
final class SecurityHeaders
{
    /**
     * Framing is forbidden outright rather than same-origin: nothing in this
     * application frames a route of its own. The two `<iframe>` elements in
     * the console render brand-controlled HTML through `srcdoc` with an empty
     * `sandbox`, which no ancestor policy touches. `X-Frame-Options` rides
     * along for browsers that still read it first.
     *
     * `object-src 'none'` kills the plugin-embedding path that `nosniff`
     * alone does not, and `base-uri 'self'` stops an injected `<base>` from
     * re-pointing every relative URL on the page.
     */
    private const CONTENT_SECURITY_POLICY = "frame-ancestors 'none'; object-src 'none'; base-uri 'self'";

    /**
     * Every powerful feature this application never asks for, plus the one it
     * does: the camera, for the door scanner (`/entrance`) and the console's
     * camera check-in. `camera=(self)` lets the application's own pages ask
     * for it and keeps it from any embedded frame; `camera=()` blocked the
     * scanner outright ("camera is not allowed in this document").
     * `payment=()` is safe because the settlement flow leaves the origin
     * entirely: the PSP's hosted page is reached with `Inertia::location()` —
     * a full navigation, not an embedded frame (`CartController::checkout()`).
     */
    private const PERMISSIONS_POLICY = 'camera=(self), microphone=(), geolocation=(), payment=()';

    /**
     * One year, subdomains included, no `preload` — preloading is a decision
     * about a whole registrable domain and belongs to whoever owns it, not to
     * a deployment of this application.
     */
    private const STRICT_TRANSPORT_SECURITY = 'max-age=31536000; includeSubDomains';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Permissions-Policy', self::PERMISSIONS_POLICY);
        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($request));

        // Only over TLS: a browser handed HSTS on a plain HTTP response is
        // being told to pin a scheme the local development stack does not
        // serve. `isSecure()` reads `X-Forwarded-Proto` from a trusted proxy
        // (config/trustedproxy.php, #258), which is exactly the truth wanted.
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', self::STRICT_TRANSPORT_SECURITY);
        }

        return $response;
    }

    /**
     * ADR-0074, D-THM-12: stylesheets and fonts come from the application's
     * own origin only. Theme files and theme fonts included — the
     * application serves them itself rather than linking a bucket (plan
     * "Resolved" 2), so no media origin needs naming. `'unsafe-inline'`
     * covers server-rendered `style` attributes, the root template's inline
     * `<style>` and Vite's dev-time style injection; the dev server's origin
     * joins while `public/hot` exists. Pulse, Horizon and Telescope load
     * Figtree from fonts.bunny.net and get neither directive rather than a
     * broken page.
     */
    private function contentSecurityPolicy(Request $request): string
    {
        if ($this->isVendorDashboard($request)) {
            return self::CONTENT_SECURITY_POLICY;
        }

        $sources = trim("'self' ".$this->viteDevOrigin());

        return self::CONTENT_SECURITY_POLICY."; style-src {$sources} 'unsafe-inline'; font-src {$sources}";
    }

    private function viteDevOrigin(): string
    {
        $vite = app(Vite::class);

        if (! $vite->isRunningHot()) {
            return '';
        }

        $parts = parse_url(trim((string) file_get_contents($vite->hotFile())));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private function isVendorDashboard(Request $request): bool
    {
        // Spatie's health page loads Inter from rsms.me.
        if ($request->is('admin/health', 'admin/health/*')) {
            return true;
        }

        foreach (['pulse.path', 'horizon.path', 'telescope.path'] as $key) {
            $path = trim((string) config($key, ''), '/');

            if ($path !== '' && $request->is($path, $path.'/*')) {
                return true;
            }
        }

        return false;
    }
}
