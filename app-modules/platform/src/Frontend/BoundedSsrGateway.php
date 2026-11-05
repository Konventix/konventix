<?php

declare(strict_types=1);

namespace Konventix\Platform\Frontend;

use Exception;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\Response;
use Inertia\Ssr\SsrException;

/**
 * Inertia's SSR gateway with a bound on how long a visitor waits for it
 * (#653, ADR-0049 §6).
 *
 * `Inertia\Ssr\HttpGateway` posts the page with Laravel's HTTP client
 * defaults: 10 s to connect and 30 s in all. An SSR process that is gone and
 * refuses the connection costs nothing, the gateway answers `null` and Inertia
 * ships the client-rendering shell. One that is wedged, or whose Service points
 * at nothing and swallows packets, holds *every* page request for those 10 to
 * 30 s first — an outage of the ssr role would become an outage of the whole
 * site, where the point of the fallback is that it stays a slowdown. A render
 * takes well under a second, so a request that has not been answered in
 * `inertia.ssr.timeout` seconds is given up on and the page renders in the
 * browser, as it did before SSR was switched on.
 *
 * Everything but the two timeouts is the vendor method; the vendor class has
 * no hook for them, which is why it is copied rather than wrapped.
 * `inertia.ssr.connect_timeout` is the (shorter) bound on reaching the process
 * at all.
 *
 * The operator console stays out of SSR unless `inertia.ssr.console` says
 * otherwise (operator's decision, 2026-11-05): nobody needs its first paint
 * sooner, and some of its pages render differently on the server and in the
 * browser. Only the test suite turns it on, to keep rendering every console
 * screen on the server. A page is console by its component name, the same rule
 * `layoutKindFor()` in `resources/js/app.ts` picks the console's shell by.
 */
final class BoundedSsrGateway extends HttpGateway
{
    private const string CONSOLE_PAGE_PREFIX = 'admin/';

    /**
     * @param  array<string, mixed>  $page
     */
    public function dispatch(array $page, ?Request $request = null): ?Response
    {
        if ((self::isConsolePage($page) && ! config('inertia.ssr.console', false)) || ! $this->ssrIsEnabled($request ?? request())) {
            return null;
        }

        $isHot = Vite::isRunningHot();

        if (! $isHot && $this->shouldEnsureBundleExists() && ! $this->bundleExists()) {
            return null;
        }

        $url = $isHot
            ? $this->getHotUrl('/__inertia_ssr')
            : $this->getProductionUrl('/render');

        try {
            $response = Http::connectTimeout(self::seconds('connect_timeout', 0.5))
                ->timeout(self::seconds('timeout', 2.0))
                ->post($url, $page);

            if ($response->failed()) {
                $this->handleSsrFailure($page, $response->json());

                return null;
            }

            if (! $data = $response->json()) {
                return null;
            }

            return new Response(
                implode("\n", $data['head'] ?? []),
                $data['body'] ?? ''
            );
        } catch (Exception $e) {
            if ($e instanceof StrayRequestException || $e instanceof SsrException) {
                throw $e;
            }

            $this->handleSsrFailure($page, [
                'error' => $e->getMessage(),
                'type' => 'connection',
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $page
     */
    private static function isConsolePage(array $page): bool
    {
        $component = $page['component'] ?? null;

        return is_string($component) && str_starts_with($component, self::CONSOLE_PAGE_PREFIX);
    }

    private static function seconds(string $key, float $default): float
    {
        $value = config("inertia.ssr.{$key}", $default);

        return is_numeric($value) && (float) $value > 0 ? (float) $value : $default;
    }
}
