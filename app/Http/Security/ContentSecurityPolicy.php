<?php

declare(strict_types=1);

namespace App\Http\Security;

/**
 * Builds the Content-Security-Policy strings (#399). Pure: everything it
 * needs is handed in by `SecurityHeaders`, which is what makes it safe under
 * Octane — nothing here is remembered between requests — and unit-testable.
 *
 * The allow-list and the evidence for each entry live in
 * `.superpowers/sdd/2026-10-12-release-0-23-5/csp-survey.md`; the short
 * version is that the application's own origin carries scripts, styles,
 * fonts, workers and connections, and the two inline scripts of the root
 * template carry a per-request nonce.
 *
 * Images may come from any HTTPS host (`img-src https:`): imported Eventula
 * content and user markdown embed pictures from anywhere, and an image cannot
 * execute script. The media origins stay named for the plain-http ones.
 */
final class ContentSecurityPolicy
{
    /**
     * @param  list<string>  $mediaOrigins  foreign origins media is fetched from (img/media-src)
     * @param  array{script?: string, style?: string, img?: string, connect?: string, frame?: string}  $extra  operator-added sources, space or comma separated
     * @param  string  $host  the request's host[:port] — the websocket origin (Reverb is same-host behind the ingress, ADR-0049)
     * @param  list<string>  $devOrigins  the Vite dev server's http origin and the Reverb dev endpoint, only while it runs
     */
    public function __construct(
        private readonly string $nonce,
        private readonly bool $secure,
        private readonly string $host,
        private readonly array $mediaOrigins = [],
        private readonly array $extra = [],
        private readonly string $reportUri = '/csp-report',
        private readonly ?string $viteOrigin = null,
        private readonly array $devOrigins = [],
    ) {}

    /** The policy as it was before #399: framing, plugins, base URI, styles, fonts. */
    public static function base(?string $viteOrigin = null): string
    {
        $sources = trim("'self' ".$viteOrigin);

        return "frame-ancestors 'none'; object-src 'none'; base-uri 'self'; style-src {$sources} 'unsafe-inline'; font-src {$sources}";
    }

    /** Pulse, Horizon, Telescope and the health page: their views carry inline scripts nothing can nonce. */
    public static function vendorDashboard(): string
    {
        return "frame-ancestors 'none'; object-src 'none'; base-uri 'self'";
    }

    /** A JSON answer is never a document; it may not load or frame anything. */
    public static function data(): string
    {
        return "default-src 'none'; frame-ancestors 'none'";
    }

    /**
     * @param  bool  $strictStyles  nonce instead of 'unsafe-inline' — the candidate measured through Report-Only
     */
    public function document(bool $strictStyles = false): string
    {
        $dev = $this->viteOrigin === null ? [] : [$this->viteOrigin];
        $nonce = "'nonce-{$this->nonce}'";

        $directives = [
            "default-src 'self'",
            $this->directive('script-src', ["'self'", $nonce, "'wasm-unsafe-eval'", "'report-sample'"], $dev, $this->list($this->extra['script'] ?? '')),
            $this->directive('style-src', $strictStyles ? ["'self'", $nonce] : ["'self'", "'unsafe-inline'"], $dev, $this->list($this->extra['style'] ?? '')),
            $this->directive('font-src', ["'self'"], $dev),
            $this->directive('img-src', ["'self'", 'data:', 'blob:', 'https:'], $dev, $this->mediaOrigins, $this->list($this->extra['img'] ?? '')),
            $this->directive('media-src', ["'self'", 'blob:'], $this->mediaOrigins),
            $this->directive('connect-src', ["'self'", $this->websocketOrigin()], $dev, $this->devOrigins, $this->list($this->extra['connect'] ?? '')),
            "worker-src 'self'",
            "manifest-src 'self'",
            $this->directive('frame-src', $this->list($this->extra['frame'] ?? '') === [] ? ["'none'"] : $this->list($this->extra['frame'] ?? '')),
            "form-action 'self'",
            "frame-ancestors 'none'",
            "object-src 'none'",
            "base-uri 'self'",
        ];

        if ($this->secure) {
            $directives[] = 'upgrade-insecure-requests';
        }

        $directives[] = 'report-uri '.$this->reportUri;
        $directives[] = 'report-to csp';

        return implode('; ', $directives);
    }

    private function websocketOrigin(): string
    {
        return ($this->secure ? 'wss://' : 'ws://').$this->host;
    }

    /**
     * @param  list<string>  ...$groups
     */
    private function directive(string $name, array ...$groups): string
    {
        return $name.' '.implode(' ', array_values(array_unique(array_merge(...$groups))));
    }

    /**
     * Operator-supplied sources: split, and drop anything that could end the
     * directive or add one (`;`, quotes other than the keyword form, commas).
     *
     * @return list<string>
     */
    private function list(string $value): array
    {
        $sources = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(
            $sources,
            static fn (string $source): bool => preg_match('/^[A-Za-z0-9\-.:*\/_\'\[\]]+$/', $source) === 1,
        ));
    }
}
