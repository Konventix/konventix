/**
 * The Reverb app key is per brand (ADR-0025), so it rides in on the Inertia
 * page rather than a build-time VITE constant (`app.ts`'s `configureEcho`).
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
export function brandReverbKey(id = 'app'): string | undefined {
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
        return JSON.parse(script.textContent).props?.reverb?.key ?? undefined;
    } catch {
        return undefined;
    }
}
