import type { FrameworkConfig } from '@inertiajs/vite';

/**
 * The Inertia Vite plugin's Vue setup with one change: the SSR entry queues its
 * renders (`ssrRenderQueue.ts`). The plugin takes a framework config for exactly
 * this, and the rest is copied from its built-in one for `@inertiajs/vue3`
 * (`node_modules/@inertiajs/vite/dist/index.js`, 3.6): compare it on a version
 * bump. `@/` resolves because the template lands in `resources/js/app.ts`.
 */
export const vueWithQueuedRenders: FrameworkConfig = {
    package: '@inertiajs/vue3',
    extensions: ['.vue'],
    extractDefault: true,
    ssr: (configureCall, options) => `
import createServer from '@inertiajs/vue3/server'
import { renderToString } from 'vue/server-renderer'
import { oneRenderAtATime } from '@/lib/ssrRenderQueue'

const render = await ${configureCall}

const renderPage = oneRenderAtATime((page) => render(page, renderToString))

if (import.meta.env.PROD) {
  createServer(renderPage${options})
}

export default renderPage
`,
};
