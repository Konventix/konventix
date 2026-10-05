import vue from '@vitejs/plugin-vue';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

/**
 * Vitest gets its own config so it never loads `vite.config.ts`.
 *
 * Two reasons, and the first is fatal: the Laravel Vite plugin refuses to run
 * under `CI=true` ("You should not run the Vite HMR server in CI") because
 * what it sees is a dev server starting. It is right about that in general and
 * wrong here — these are unit tests with no Laravel and no manifest in them.
 * The second is cost: the build config also runs `wayfinder:generate`, which
 * is most of a two-minute build, for tests that need none of it.
 *
 * Most tests are plain TypeScript over pure functions in the default `node`
 * environment. The Vue plugin is here for the few component tests
 * (`@vue/test-utils`), which opt into a DOM per file with
 * `// @vitest-environment jsdom` rather than moving every test onto jsdom.
 * `?raw` imports (`brandShape.test.ts`) pass the plugin untouched.
 *
 * The `@` alias is mirrored from `vite.config.ts` so a test can import the way
 * the application does. The globs cover the modules as well as the host: a
 * module's own `resources/js` is exactly the blind spot tsconfig, eslint and
 * prettier each had to be widened for, and it would have been this one too.
 */
export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        include: [
            'resources/js/**/*.{test,spec}.{ts,tsx}',
            'app-modules/*/resources/js/**/*.{test,spec}.{ts,tsx}',
        ],
    },
});
