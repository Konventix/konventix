type PageReverb = {
    key?: string | null;
    authEndpoint?: string | null;
    app?: string | null;
};

/**
 * The Reverb app key is per host — the brand's, or on the admin host the
 * operator console's (ADR-0025, #374) — so it rides in on the Inertia page
 * rather than a build-time VITE constant (`app.ts`'s `configureEcho`), with
 * the endpoint private channels authorise at.
 *
 * **Root cause of #340's silent freeze.** Inertia v3 moved the page payload
 * off the root element's own `data-page` attribute and into a sibling
 * `<script data-page="{id}" type="application/json">` tag — in both the SSR
 * body (`@inertiajs/core`'s server renderer, `renderToString`) and the
 * client-only fallback (`vendor/inertiajs/inertia-laravel`'s
 * `Inertia\View\Components\App::render()`). `#app` itself carries no
 * `data-page` anymore. Reading it from there — `document.getElementById(id)
 * ?.dataset.page`, this function's shape before #340 — always answered
 * `undefined`, so `configureEcho()` never had a brand key to fall back on.
 * On a host whose image also strips the build-time `VITE_REVERB_*` values
 * (the dev cluster), that left `key: undefined`: `new Pusher(undefined, …)`
 * throws synchronously, before any WebSocket is ever opened, and the
 * composable's own `try { echo()… } catch {}` swallowed it without a trace.
 */
function pageReverb(id: string): PageReverb | undefined {
    if (typeof document === 'undefined') {
        return undefined; // SSR build; Echo only runs in the browser.
    }

    const script = document.querySelector(
        `script[data-page="${id}"][type="application/json"]`,
    );

    if (!script?.textContent) {
        return undefined;
    }

    try {
        return JSON.parse(script.textContent).props?.reverb ?? undefined;
    } catch {
        return undefined;
    }
}

/**
 * The Reverb app key the page carries: the brand's on a brand host, the
 * operator console's on the admin host. `undefined` when there is none.
 */
export function brandReverbKey(id = 'app'): string | undefined {
    return pageReverb(id)?.key ?? undefined;
}

/**
 * The key Echo is configured with. A brand host falls back to the build-time
 * `fallback` (VITE_REVERB_APP_KEY) when the page carries none, as before
 * (#340). The console (`app === 'operator'`) never does: that constant is a
 * brand app's key, and a console without an operator app must have no
 * websocket rather than one on the wrong app (#374).
 */
export function echoAppKey(
    fallback: string | undefined,
    id = 'app',
): string | undefined {
    const reverb = pageReverb(id);

    if (reverb?.app === 'operator') {
        return reverb.key ?? undefined;
    }

    return reverb?.key ?? fallback;
}

/**
 * Echo's `authEndpoint`, only when the page names one (the console's
 * `/admin/broadcasting/auth`). An empty object otherwise: laravel-echo
 * spreads these options over its defaults, so an `authEndpoint: undefined`
 * would erase the default `/broadcasting/auth` brand hosts rely on.
 */
export function reverbAuthOptions(id = 'app'): { authEndpoint?: string } {
    const endpoint = pageReverb(id)?.authEndpoint;

    return typeof endpoint === 'string' && endpoint !== ''
        ? { authEndpoint: endpoint }
        : {};
}
