<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Analytics\AnalyticsSettings;
use Konventix\Platform\Analytics\PlausibleRelay;
use Konventix\Platform\Brands\BrandContext;

/**
 * The brand host's Plausible relay (#90, D-ANA-03, ADR-0101): `GET /site/s.js`
 * and `POST /site/e`. Both live in the `lean` group, so a call starts no
 * session, sets no cookie and needs no CSRF token, and both answer 404 unless
 * analytics is on for the resolved brand: a brand without a script id, or an
 * instance that is switched off, has no such route as far as anyone can tell.
 */
final class AnalyticsRelayController
{
    public function __construct(
        private readonly AnalyticsSettings $settings,
        private readonly PlausibleRelay $relay,
        private readonly BrandContext $brand,
    ) {}

    public function script(): Response
    {
        $scriptId = $this->scriptId();
        $source = $this->relay->script($scriptId);

        if ($source === null) {
            return response('', 502, ['Cache-Control' => 'no-store']);
        }

        // An hour in the browser; the six hours are the server's cache.
        return response($source, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function event(Request $request): Response
    {
        $scriptId = $this->scriptId();

        // Declared length first, so an oversized body is never read.
        if ((int) $request->headers->get('Content-Length', '0') > PlausibleRelay::EVENT_MAX_BYTES) {
            return response('', 413);
        }

        $body = $request->getContent();

        if (strlen($body) > PlausibleRelay::EVENT_MAX_BYTES) {
            return response('', 413);
        }

        if ($body === '' || ! $this->relay->event($scriptId, $body, $request->ip(), $request->userAgent())) {
            return response('', 502);
        }

        return response('', 202);
    }

    private function scriptId(): string
    {
        return $this->settings->scriptIdFor($this->brand->current()) ?? abort(404);
    }
}
