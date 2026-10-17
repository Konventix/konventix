// @vitest-environment jsdom
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import { focusOnNavigate } from './focusOnNavigate';

function fakeRouter() {
    let handler: ((event: CustomEvent) => void) | undefined;
    const on = vi.fn(
        (_event: string, callback: (event: CustomEvent) => void) => {
            handler = callback;

            return () => (handler = undefined);
        },
    );
    const fire = (url: string, cached = false) =>
        handler?.(
            new CustomEvent('inertia:navigate', {
                detail: { page: { url }, cached },
            }),
        );

    return { router: { on }, fire };
}

describe('focusOnNavigate', () => {
    beforeEach(() => {
        document.body.innerHTML =
            '<input id="field"><main id="main-content" tabindex="-1"></main>';
        (document.getElementById('field') as HTMLInputElement).focus();
    });

    it('leaves focus alone on the initial page load', async () => {
        const { router, fire } = fakeRouter();
        focusOnNavigate(router);
        fire('/a');
        await nextTick();
        expect(document.activeElement?.id).toBe('field');
    });

    it('moves focus to main after a visit to a new URL, also from the prefetch cache', async () => {
        const { router, fire } = fakeRouter();
        focusOnNavigate(router);
        fire('/a');
        fire('/b', true);
        await nextTick();
        expect(document.activeElement?.id).toBe('main-content');
    });

    it('does not move focus when the URL did not change', async () => {
        const { router, fire } = fakeRouter();
        focusOnNavigate(router);
        fire('/a');
        fire('/a');
        await nextTick();
        expect(document.activeElement?.id).toBe('field');
    });

    it('does not move focus for a query-only or hash-only change', async () => {
        const { router, fire } = fakeRouter();
        focusOnNavigate(router);
        fire('/gallery/1');
        fire('/gallery/1?image=3');
        fire('/gallery/1?image=3#top');
        fire('/gallery/1');
        await nextTick();
        expect(document.activeElement?.id).toBe('field');
    });

    it('moves focus when the pathname changes, query or not', async () => {
        const { router, fire } = fakeRouter();
        focusOnNavigate(router);
        fire('/gallery/1?image=3');
        fire('/gallery/2?image=3');
        await nextTick();
        expect(document.activeElement?.id).toBe('main-content');
    });

    it('does nothing when the shell has no main target', async () => {
        document.body.innerHTML = '<input id="field">';
        const { router, fire } = fakeRouter();
        focusOnNavigate(router);
        fire('/a');
        expect(() => fire('/b')).not.toThrow();
        await nextTick();
    });
});
