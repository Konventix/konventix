<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\ContentSecurityPolicy;
use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Storage\MediaOrigins;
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
 * The Content-Security-Policy (#399) is nonce-based and enforced by default.
 * The nonce is minted per request BEFORE the controller runs and handed to
 * Vite, which stamps it on every tag it emits; the two inline scripts of
 * `resources/views/app.blade.php` read it from there. `CSP_MODE`
 * (config/security.php) is the rollback that needs no release. The policy
 * itself is `ContentSecurityPolicy`.
 */
final class SecurityHeaders
{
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
        // Minted for every request, here, before anything renders: Vite is a
        // singleton that Octane does not reset between requests, so a nonce
        // set once would be replayed to every later visitor and defeat the
        // policy. The same value goes into the header below.
        $nonce = base64_encode(random_bytes(16));
        app(Vite::class)->useCspNonce($nonce);

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Permissions-Policy', self::PERMISSIONS_POLICY);

        $this->contentSecurityPolicy($request, $response, $nonce);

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
     * Which policy a response gets (#399, ADR-0074 D-THM-12):
     *
     * - vendor dashboards (Pulse, Horizon, Telescope, health): framing, plugins
     *   and base URI only — their views carry inline scripts and fonts from
     *   foreign hosts that no nonce can reach;
     * - JSON answers (token API, webhooks, XHR errors): `default-src 'none'`;
     * - everything else: the nonce-based document policy. `CSP_MODE` decides
     *   whether it is enforced, only reported, or replaced by the pre-#399
     *   base policy; while enforced and `CSP_STRICT_STYLE_REPORT` is on, a
     *   stricter style policy (no `'unsafe-inline'`) goes out as Report-Only,
     *   sampled, to measure what the follow-up would break;
     * - a local development app showing Laravel's debug page keeps the base
     *   policy, because that page is made of inline scripts.
     */
    private function contentSecurityPolicy(Request $request, Response $response, string $nonce): void
    {
        $mode = (string) config('security.csp.mode', 'enforce');
        $vite = $this->viteDevOrigin();

        if ($this->isVendorDashboard($request)) {
            $response->headers->set('Content-Security-Policy', ContentSecurityPolicy::vendorDashboard());

            return;
        }

        if ($mode === 'off' || (config('app.debug') && app()->isLocal())) {
            $response->headers->set('Content-Security-Policy', ContentSecurityPolicy::base($vite));

            return;
        }

        if ($this->isData($request, $response)) {
            $response->headers->set('Content-Security-Policy', ContentSecurityPolicy::data());

            return;
        }

        $policy = $this->policy($request, $nonce, $vite);

        $response->headers->set('Reporting-Endpoints', 'csp="'.config('security.csp.report_uri').'"');

        if ($mode === 'report-only') {
            $response->headers->set('Content-Security-Policy', ContentSecurityPolicy::base($vite));
            $response->headers->set('Content-Security-Policy-Report-Only', $policy->document());

            return;
        }

        $response->headers->set('Content-Security-Policy', $policy->document());

        if ($this->sampleStrictStyleReport()) {
            $response->headers->set('Content-Security-Policy-Report-Only', $policy->document(strictStyles: true));
        }
    }

    /**
     * The nonce-only style policy is measurement, not protection: behind its
     * own flag (`CSP_STRICT_STYLE_REPORT`, off by default) and, when on, sent
     * with one request in `CSP_STRICT_STYLE_SAMPLE` so the report volume stays
     * bounded.
     */
    private function sampleStrictStyleReport(): bool
    {
        if (! (bool) config('security.csp.strict_style_report', false)) {
            return false;
        }

        return random_int(1, max(1, (int) config('security.csp.strict_style_sample', 20))) === 1;
    }

    private function policy(Request $request, string $nonce, ?string $vite): ContentSecurityPolicy
    {
        /** @var array{script?: string, style?: string, img?: string, connect?: string, frame?: string} $extra */
        $extra = (array) config('security.csp.extra', []);

        return new ContentSecurityPolicy(
            nonce: $nonce,
            secure: $request->isSecure(),
            host: $request->getHttpHost(),
            mediaOrigins: app(MediaOrigins::class)->forRequest(),
            extra: $extra,
            reportUri: (string) config('security.csp.report_uri', '/csp-report'),
            viteOrigin: $vite,
            devOrigins: $this->devOrigins($vite),
        );
    }

    /**
     * The dev server's websocket (HMR, only while `public/hot` exists) and, on
     * a local app, the Reverb endpoint the bundle was built with
     * (`VITE_REVERB_*`) — also for a plain `vite build` without the dev
     * server, whose bundle connects to that endpoint directly instead of the
     * same-host `/ws` of a deployment.
     *
     * @return list<string>
     */
    private function devOrigins(?string $vite): array
    {
        $origins = $vite === null ? [] : [preg_replace('#^http#', 'ws', $vite) ?? $vite];

        if ($vite === null && ! app()->isLocal()) {
            return [];
        }

        $reverb = (array) config('security.csp.dev_reverb', []);

        if (is_string($reverb['host'] ?? null) && $reverb['host'] !== '') {
            $scheme = ($reverb['scheme'] ?? 'http') === 'https' ? 'wss' : 'ws';
            $port = $reverb['port'] ?? null;
            $origins[] = $scheme.'://'.$reverb['host'].(is_numeric($port) ? ':'.$port : '');
        }

        return $origins;
    }

    /**
     * Only an HTML page is a document. A JSON body, an image, a PDF, a font or
     * a stylesheet loads nothing, so it gets the minimal policy without the
     * per-brand media-origin lookup (a query for every media request). An
     * Inertia visit answers JSON too, but a browser can show it as a page
     * (history restore), so it keeps the document policy.
     */
    private function isData(Request $request, Response $response): bool
    {
        if ($request->headers->has('X-Inertia') || $response->headers->has('X-Inertia')) {
            return false;
        }

        if ($response instanceof JsonResponse || $request->is('v1', 'v1/*')) {
            return true;
        }

        $type = strtolower((string) $response->headers->get('Content-Type', ''));

        return $type !== '' && ! str_contains($type, 'html');
    }

    private function viteDevOrigin(): ?string
    {
        $vite = app(Vite::class);

        if (! $vite->isRunningHot()) {
            return null;
        }

        $parts = parse_url(trim((string) file_get_contents($vite->hotFile())));

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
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
