import type { InertiaConfig } from '@inertiajs/core';
import { createInertiaApp, http, router } from '@inertiajs/vue3';
import { configureEcho } from '@laravel/echo-vue';
import type { DefineComponent } from 'vue';
import { initializeTheme } from '@/composables/useAppearance';
import { startAnalytics } from '@/lib/analytics';
import { followThemeSelection } from '@/lib/brandTheme';
import {
    configureDateTime,
    dateTimeSettingsOf,
    deferBrowserZoneUntilHydrated,
    pinBrowserZoneForServer,
} from '@/lib/datetime';
import { brandNameOf, documentTitle } from '@/lib/documentTitle';
import { initializeFlashToast } from '@/lib/flashToast';
import { focusOnNavigate } from '@/lib/focusOnNavigate';
import { followLocale, installI18n, loadCatalogs } from '@/lib/i18n';
import { provideRenderContext } from '@/lib/renderContext';
import { resolveReverbEndpoint } from '@/lib/reverbEndpoint';
import { echoAppKey, reverbAuthOptions } from '@/lib/reverbKey';
import { sessionPrimer } from '@/lib/sessionPrimer';
import { start as startSession } from '@/routes/platform/session';

/**
 * The Reverb app key is per host — the brand's, or on the admin host the
 * operator console's (ADR-0025, #374) — read off the Inertia page
 * (`echoAppKey`, #340) rather than a build-time VITE constant. Host,
 * port and scheme are resolved by `resolveReverbEndpoint` (ADR-0049 §5): dev
 * keeps the build-time VITE values, production derives them from the page
 * itself.
 */
configureEcho({
    broadcaster: 'reverb',
    key: echoAppKey(import.meta.env.VITE_REVERB_APP_KEY),
    // The console authorises at its own route (#374); brand hosts keep
    // Echo's default `/broadcasting/auth`.
    ...reverbAuthOptions(),
    // SSR never opens a websocket; the placeholder location is inert there.
    ...resolveReverbEndpoint(
        typeof window === 'undefined'
            ? { hostname: 'localhost', protocol: 'http:', port: '' }
            : window.location,
        {
            host: import.meta.env.VITE_REVERB_HOST,
            port: import.meta.env.VITE_REVERB_PORT,
            scheme: import.meta.env.VITE_REVERB_SCHEME,
        },
    ),
});

/**
 * The document-title suffix is the resolved brand's name, not the
 * deployment's (ADR-0001) — a visitor on a brand host must never read the
 * operator's application name in their browser tab.
 *
 * Inertia v3 hands the title callback the page of the app instance that
 * renders the head (`titleCallback(title, page.value)`), in the browser as
 * under SSR, so the suffix is read off that page's `name` prop. There is no
 * module state: one SSR process serving two brands at once cannot mix them.
 */
const fallbackBrandName = import.meta.env.VITE_APP_NAME || 'Konventix';

/**
 * Module-local Inertia page resolution (.ai/rules/resources.md): a page
 * name resolves against the host's `resources/js/pages` AND every module's
 * `app-modules/<name>/resources/js/pages`, by identical relative path — a
 * controller says `admin/orders/Index` regardless of which side ships the
 * file. Duplicate names across sources are a build mistake and throw in dev.
 */
const hostPages = import.meta.glob<DefineComponent>('./pages/**/*.vue');
const modulePages = import.meta.glob<DefineComponent>(
    '/app-modules/*/resources/js/pages/**/*.vue',
);

const pageLoaders = new Map<string, () => Promise<DefineComponent>>();

for (const [path, loader] of Object.entries(hostPages)) {
    pageLoaders.set(path.replace('./pages/', '').replace(/\.vue$/, ''), loader);
}

for (const [path, loader] of Object.entries(modulePages)) {
    const name = path
        .replace(/^\/app-modules\/[^/]+\/resources\/js\/pages\//, '')
        .replace(/\.vue$/, '');

    if (import.meta.env.DEV && pageLoaders.has(name)) {
        throw new Error(
            `Duplicate Inertia page name "${name}" — ${path} collides with another pages directory.`,
        );
    }

    pageLoaders.set(name, loader);
}

type LayoutKind = 'admin' | 'auth' | 'settings' | 'topbar';

/**
 * The shells are loaded on demand (#460). Imported statically they all ended
 * up in the entry chunk, so every page — a public landing page included —
 * preloaded the operator console's sidebar, its nav and its dialogs: 346
 * `modulepreload` tags per page. Now a page pulls in only its own shell.
 */
const layoutLoaders: Record<LayoutKind, () => Promise<unknown[]>> = {
    admin: async () => [(await import('@/layouts/AdminLayout.vue')).default],
    auth: async () => [(await import('@/layouts/AuthLayout.vue')).default],
    settings: async () => {
        const [topbar, settings] = await Promise.all([
            import('@/layouts/AppTopbarLayout.vue'),
            import('@/layouts/settings/Layout.vue'),
        ]);

        return [topbar.default, settings.default];
    },
    topbar: async () => [
        (await import('@/layouts/AppTopbarLayout.vue')).default,
    ],
};

const loadedLayouts = new Map<LayoutKind, unknown[]>();

function layoutKindFor(name: string): LayoutKind {
    switch (true) {
        case name.startsWith('admin/'):
            return 'admin';
        case name.startsWith('auth/'):
            return 'auth';
        case name.startsWith('settings/'):
            return 'settings';
        default:
            return 'topbar';
    }
}

async function loadLayout(name: string): Promise<void> {
    const kind = layoutKindFor(name);

    if (!loadedLayouts.has(kind)) {
        loadedLayouts.set(kind, await layoutLoaders[kind]());
    }
}

/**
 * Two shells, and a page belongs to exactly one of them: the operator
 * console keeps its sidebar (ADR-0029), every brand-facing page — landing
 * page, static pages, member pages alike — wears the one topbar. Auth pages
 * keep their own bare shell, since a login form has nothing to navigate.
 *
 * Handed to Inertia as the *default* layout rather than assigned onto the
 * resolved page component. The distinction is not cosmetic: a page that
 * declares layout props — `defineOptions({ layout: { breadcrumbs } })`,
 * which every auth and settings page does — has a `layout` that is neither
 * undefined nor a component, so assigning "only when undefined" skipped all
 * of them and they rendered with no shell at all. As a default, Inertia
 * merges those props into the layout it picks here, which is what the
 * option is for.
 *
 * A page still overrides this by naming a component (see settings/Index),
 * and only by naming one: an explicit `layout: null` falls through to this
 * default, so opting out of the shell entirely is no longer expressible —
 * nothing needs it, since the bare-page cases are auth pages, which have a
 * shell of their own.
 *
 * `settings/` pages stack the topbar and the settings nav. `resolve()` has
 * awaited `loadLayout` for this page by the time Inertia asks (#460).
 */
function layoutFor(name: string) {
    const layouts = loadedLayouts.get(layoutKindFor(name)) ?? [];

    return layouts.length === 1 ? layouts[0] : layouts;
}

/**
 * The viewing person's own time settings, out of the page props (#243, #242):
 * their profile zone, and the date and time conventions the operator sells
 * under (`dateTimeSettingsOf`).
 *
 * In the browser they are module state (`configureDateTime`), applied in
 * `resolve()` once the page chunk has been awaited, with nothing asynchronous
 * between that and handing the component back: one visitor, one visit at a
 * time. Under SSR they are *not* module state. The process renders for many
 * visitors at once and every render awaits, so a settings object assigned in
 * `resolve()` could be replaced by another request before this one rendered
 * (review finding, #653). There they ride on the Vue app instead
 * (`withApp`, `provideRenderContext`).
 *
 * A page that had to ask for the zone itself is a page that could forget to,
 * which is why this is not a per-page prop.
 */
type SharedProps = InertiaConfig['sharedPageProps'];

function applyDateTimeSettings(props?: Partial<SharedProps>): void {
    configureDateTime(dateTimeSettingsOf(props));
}

createInertiaApp({
    title: (title, page) =>
        documentTitle(title, brandNameOf(page.props, fallbackBrandName)),
    resolve: async (name, visit) => {
        const loader = pageLoaders.get(name);

        if (!loader) {
            throw new Error(`Inertia page not found: ${name}`);
        }

        const localeChain = visit?.props?.localeChain ?? ['en'];

        // The catalogs ride along with the page chunk, so `installI18n` can
        // hand them to the plugin synchronously (see `loadCatalogs`). A
        // catalog chunk that fails to load leaves the page in its current
        // language rather than rejecting the visit into a blank page.
        const [component, catalogsLoaded] = await Promise.all([
            loader(),
            loadCatalogs(localeChain),
            loadLayout(name),
        ]);

        // A client-side visit may arrive in another language (ADR-0068 §4);
        // only follow it once its catalogs are here, so a later visit that
        // loads them still switches.
        if (catalogsLoaded) {
            followLocale(localeChain);
        }

        // Last, with no await after it: see `applyDateTimeSettings`. Not under
        // SSR, where the settings belong to the render (`withApp`).
        if (!import.meta.env.SSR) {
            applyDateTimeSettings(visit?.props);
        }

        return component;
    },
    layout: (name: string) => layoutFor(name),
    // ADR-0068 §1: `$t` reads the module catalogs along the server's locale
    // chain. Once per Vue app — per request under SSR, once in the browser.
    withApp: (app, { ssr, page }) => {
        installI18n(app, { chain: page.props.localeChain ?? ['en'], ssr });

        // Server and browser must agree on the first render (#653).
        if (ssr) {
            // The language and the time settings of THIS render, found by the
            // formatters through the app rather than through module state the
            // other renders in flight would overwrite.
            provideRenderContext(app, {
                language: page.props.localeChain?.[0] ?? 'en',
                dateTime: dateTimeSettingsOf(page.props),
            });
            pinBrowserZoneForServer();
        } else {
            deferBrowserZoneUntilHydrated(app);

            // Plausible (#90): only when the server sent the `analytics` prop,
            // i.e. a brand host with a site and an instance switched on.
            startAnalytics(page, (listener) =>
                router.on('navigate', (event) => listener(event.detail.page)),
            );
        }
    },
    progress: {
        // Semantic token, not a palette value — the brand accent re-colors the
        // progress bar along with everything else (ADR-0008).
        color: 'var(--accent)',
    },
});

// This will set light / dark mode on page load...
initializeTheme();

// ...and keep the brand's theme stylesheet in step with the page (ADR-0074).
followThemeSelection();

// This will listen for flash toast data from the server...
initializeFlashToast();
focusOnNavigate(router);

// A guest whose page came from the guest page cache has no session yet; the
// first write fetches one so it does not answer 419 (spec 0.24.0 §4b).
http.onRequest(sessionPrimer(startSession().url));
