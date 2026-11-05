import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig } from 'vite';
import { type ManifestOptions, VitePWA } from 'vite-plugin-pwa';
import { shellGuard } from './resources/js/entrance/lib/shellGuard';
import { vueWithQueuedRenders } from './resources/js/lib/ssrFramework';
import entrancePrecache from './resources/js/entrance/precache.json' with { type: 'json' };
import entranceManifest from './resources/js/entrance/webmanifest.json' with { type: 'json' };

export default defineConfig({
    // The SSR bundle (`vite build --ssr`) is self-contained: Vite would
    // otherwise leave vue, @inertiajs/* and every UI library as bare imports
    // that the SSR process resolves from `node_modules` at run time, and the
    // image deletes `node_modules` after the build and carries no npm. With
    // everything inlined the ssr role needs the `node` binary and the bundle,
    // nothing else (#653, ADR-0049 §6). Node's own modules stay external.
    ssr: {
        noExternal: true,
    },
    build: {
        modulePreload: {
            // `moduleComponents` lazily imports ~420 components through
            // `import.meta.glob`. Vite lists every one of their dependency
            // chunks in a `__vite__mapDeps` table inside that chunk: 136 KB
            // of file names that every public and console page loaded
            // although it renders a handful of blocks (#653, AP4). Without
            // the JS entries a lazy component still loads, its own imports
            // just resolve one hop later instead of in parallel. Style
            // files stay in the table: dropping them would render a lazy
            // component unstyled until its CSS arrives.
            resolveDependencies: (_filename, deps, { hostId }) =>
                /\/moduleComponents[.-]/.test(hostId)
                    ? deps.filter((dep) => dep.endsWith('.css'))
                    : deps,
        },
        rolldownOptions: {
            output: {
                // Rolldown's automatic splitting gives every shared module its
                // own chunk. The console's component library (reka-ui
                // primitives, shadcn-style wrappers, icons) is thousands of
                // tiny modules, and each page's `@vite` call preloaded the
                // closure of all of them: 346 `modulepreload` tags and a
                // 13 KB `Link` header per response (#460). Grouping them into
                // a few chunks keeps the same bytes but a handful of requests.
                // Not recursive: the entrance client shares helpers with the
                // console, and pulling those into a group would drag the whole
                // group into the door tablet's precache (the Vue runtime, the
                // entrance client and the lazy QR decoder keep default
                // splitting; precache.json matches them by name). The
                // wayfinder route files stay ungrouped on purpose: one chunk
                // of all of them costs every public page ~400 KB it does not
                // use.
                codeSplitting: {
                    groups: [
                        {
                            name: 'vendor-reka',
                            includeDependenciesRecursively: false,
                            test: /node_modules\/(reka-ui|@floating-ui)\//,
                        },
                        {
                            name: 'ui',
                            includeDependenciesRecursively: false,
                            test: /resources\/js\/components\/ui\//,
                        },
                        // Console-only groups (#653, AP3/AP4). The wayfinder
                        // barrels of resources/js/routes/admin import every child
                        // route module, so a page that wanted one route preloaded
                        // 25 to 30 tiny chunks. One group makes it one request of
                        // ~35 KB gzip that every console page shares and caches;
                        // measured median console page: 68 -> 62 chunks, +28 KB
                        // gzip. No public page imports these paths, so their
                        // closures are unchanged (contrib/perf/bytes.py). The shell
                        // leaf `admin/selection` stays out so the shell closure is
                        // not widened. A group that a public page also uses would
                        // be a regression: the seating plan components were tried
                        // and cost seating/Pick +60 KB gzip, so they stay split.
                        {
                            name: 'routes-admin',
                            includeDependenciesRecursively: false,
                            test: /resources\/js\/routes\/admin\/(?!selection\/)/,
                        },
                        {
                            name: 'console-table',
                            includeDependenciesRecursively: false,
                            test: /(resources\/js\/(components\/admin\/(data-table\/|DataTableToolbar)|composables\/(useDataTable|useSelectionListFilters)|lib\/(selectionFilters|columnMeta|sortableColumns))|node_modules\/@tanstack\/)/,
                        },
                        {
                            name: 'console-common',
                            includeDependenciesRecursively: false,
                            test: /resources\/js\/(components\/(admin\/AdminPageHeader|InputError)|composables\/useUnsavedChanges|lib\/money)/,
                        },
                        {
                            name: 'vendor-icons',
                            includeDependenciesRecursively: false,
                            test: /node_modules\/@lucide\//,
                        },
                    ],
                },
            },
        },
    },
    plugins: [
        laravel({
            // The second entry is the offline entrance client (ADR-0002's one
            // sanctioned runtime carve-out, ADR-0033's trust model). It is a
            // separate bundle rather than an Inertia page because it has to
            // boot and decide with no network at all — an Inertia page needs a
            // server response before it can render anything.
            input: [
                'resources/css/app.css',
                'resources/js/app.ts',
                'resources/js/entrance/entrance-client.ts',
                // The brand-facing shell is an entry so the manifest always
                // keys it by source path: settings/Index.vue also imports it
                // statically, and a module that is both lazy and shared
                // otherwise ends up in an anonymous chunk that app.blade.php
                // cannot name in `@vite` (#460).
                'resources/js/layouts/AppTopbarLayout.vue',
            ],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        inertia({ frameworks: vueWithQueuedRenders }),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
        // Precaches the entrance client's own shell so a scanner that is
        // power-cycled at a venue with no uplink still boots. Deliberately
        // scoped to /entrance: the rest of the app is online-only by design,
        // and precaching it would ship megabytes of admin UI to a door tablet.
        VitePWA({
            // Prompt mode (patch 0.15.1): a new worker waits instead of
            // taking over silently, and the door shows "New version
            // available" (lib/useAppUpdate.ts). The generated worker then
            // listens for `{type: 'SKIP_WAITING'}` and has no skipWaiting on
            // install; cleanupOutdatedCaches stays on.
            registerType: 'prompt',
            injectRegister: null,
            filename: 'entrance-sw.js',
            manifestFilename: 'entrance.webmanifest',
            scope: '/entrance',
            base: '/',
            // In resources/js/entrance/webmanifest.json so a unit test can hold
            // it to the installability rules: without a 192 and a 512 px icon
            // browsers never offer to install the door app (#387). This is the
            // door's manifest; public/manifest.json belongs to the main app.
            manifest: entranceManifest as Partial<ManifestOptions>,
            workbox: {
                globDirectory: 'public',
                // Only this client's own bundle. Its styles are scoped inside
                // the SFC, so it needs none of the app's Tailwind CSS — and a
                // door tablet should not be made to carry the admin UI. What
                // the door must be able to boot offline is the entry's whole
                // static-import closure: the Vue runtime chunks, the SFC
                // export helper (#338), and any chunk Rollup splits off
                // because the console shares it (`camera-*`, with the
                // bundler's `rolldown-runtime-*`, found in Task 3.13), plus
                // the lazily loaded QR fallback (`fallbackDecoder-*`) and its
                // wasm, which are precached for the outage although they load
                // lazily. The patterns live in `resources/js/entrance/precache.json`
                // so `contrib/check-entrance-precache.mjs` can hold this list
                // to the built manifest: the MR pipeline runs it after
                // `npm run build:ssr` and fails when a chunk of the entry is
                // not covered. A new shared chunk therefore breaks CI, not a
                // scanner in a cellar.
                globPatterns: entrancePrecache.globPatterns,
                // The zxing wasm is about 1 MB; workbox's default ceiling is
                // 2 MiB per file.
                maximumFileSizeToCacheInBytes: 5 * 1024 * 1024,
                runtimeCaching: [
                    {
                        // The shell is a Laravel view, not a static file, so it
                        // cannot be precached at build time. NetworkFirst caches
                        // it on the first online visit and serves that copy when
                        // the uplink is gone — without this the PWA has a bundle
                        // it can never reach, which defeats the whole carve-out.
                        urlPattern: ({ url }: { url: URL }) =>
                            url.pathname === '/entrance',
                        handler: 'NetworkFirst',
                        options: {
                            cacheName: 'entrance-shell',
                            networkTimeoutSeconds: 3,
                            // An error page or a foreign page is not "the
                            // network answered": the saved shell stays, and
                            // only a genuine shell is saved (#669,
                            // lib/shellGuard.ts).
                            plugins: [shellGuard],
                        },
                    },
                    {
                        // Safety net if a future Vite splits another chunk off
                        // the entry: whatever the shell loads from
                        // /build/assets/ is kept after the first online use,
                        // so the second boot works offline.
                        urlPattern: ({ url }: { url: URL }) =>
                            url.pathname.startsWith('/build/assets/') &&
                            /\.(js|wasm)$/.test(url.pathname),
                        handler: 'CacheFirst',
                        options: { cacheName: 'entrance-assets' },
                    },
                ],
                // The API is deliberately never cached, at build time or at
                // runtime: stale keys or a stale delta must come from
                // IndexedDB, where the client knows how old they are and can
                // say so, not from an HTTP cache that silently looks fresh.
                // No navigation fallback either: its default target
                // (`index.html`) is not precached and does not exist, and
                // workbox throws on it while the worker starts. /entrance is
                // served by the NetworkFirst route above.
                navigateFallback: null,
                // The workbox runtime goes inside entrance-sw.js. Emitted as
                // a separate file it lands in public/build/, while the worker
                // is served from the site root and imports it from there —
                // a 404 that kept the worker from ever starting: no offline
                // cache and no SKIP_WAITING handler (#392).
                inlineWorkboxRuntime: true,
                // The first worker takes over the page it was installed from,
                // so the shell can be cached on the very first visit
                // (lib/warmShell.ts). Updates still wait for SKIP_WAITING:
                // claiming happens on activation, which prompt mode only
                // reaches through the operator's "Update".
                clientsClaim: true,
            },
        }),
    ],
});
