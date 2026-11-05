import { describe, expect, it } from 'vitest';
import { vueWithQueuedRenders } from './ssrFramework';

describe('the SSR entry', () => {
    it('queues its renders and keeps the plugin server options', () => {
        const entry = vueWithQueuedRenders.ssr?.(
            'createInertiaApp({})',
            ', {"port":13714}',
        );

        expect(vueWithQueuedRenders.package).toBe('@inertiajs/vue3');
        expect(entry).toContain('const render = await createInertiaApp({})');
        expect(entry).toContain(
            'oneRenderAtATime((page) => render(page, renderToString))',
        );
        expect(entry).toContain('createServer(renderPage, {"port":13714})');
        expect(entry).toContain('export default renderPage');
    });
});
