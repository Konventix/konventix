// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

const handlers: Record<string, (event: CustomEvent) => void> = {};

vi.mock('@inertiajs/vue3', () => ({
    router: {
        on: (event: string, callback: (event: CustomEvent) => void) => {
            handlers[event] = callback;

            return () => {};
        },
    },
}));

import RouteAnnouncer from './RouteAnnouncer.vue';

const fire = (url: string) =>
    handlers.navigate(
        new CustomEvent('inertia:navigate', { detail: { page: { url } } }),
    );

describe('RouteAnnouncer', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        document.title = 'Old page – SXLan';
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('announces the new title once the debounced head update has landed', async () => {
        const wrapper = mount(RouteAnnouncer);
        const region = wrapper.get('[aria-live="polite"][aria-atomic="true"]');

        fire('/a');
        await vi.advanceTimersByTimeAsync(100);
        expect(region.text()).toBe('');

        fire('/b');
        await nextTick();
        await vi.advanceTimersByTimeAsync(1);
        // Head manager has not written the title yet: still the old one.
        expect(region.text()).toBe('');

        document.title = 'Tickets – SXLan';
        await vi.advanceTimersByTimeAsync(100);
        expect(region.text()).toBe('Tickets – SXLan');
    });

    it('announces a pathname change but not a query- or hash-only one', async () => {
        const wrapper = mount(RouteAnnouncer);
        const region = wrapper.get('[aria-live="polite"]');

        fire('/gallery/1');
        document.title = 'Gallery';
        fire('/gallery/1?image=3');
        fire('/gallery/1?image=3#top');
        await vi.advanceTimersByTimeAsync(100);
        expect(region.text()).toBe('');

        fire('/gallery/2');
        await vi.advanceTimersByTimeAsync(100);
        expect(region.text()).toBe('Gallery');
    });

    it('leaves the text unchanged for the same URL and cancels on unmount', async () => {
        const wrapper = mount(RouteAnnouncer);
        const region = wrapper.get('[aria-live="polite"]');

        fire('/a');
        fire('/b');
        document.title = 'B';
        await vi.advanceTimersByTimeAsync(100);
        expect(region.text()).toBe('B');

        document.title = 'Other';
        fire('/b');
        await vi.advanceTimersByTimeAsync(100);
        expect(region.text()).toBe('B');

        fire('/c');
        wrapper.unmount();
        await vi.advanceTimersByTimeAsync(100);
        expect(document.title).toBe('Other');
    });
});
