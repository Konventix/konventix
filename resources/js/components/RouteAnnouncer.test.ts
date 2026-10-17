// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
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
        document.title = 'Tickets – SXLan';
    });

    it('announces the document title after a visit to a new URL only', async () => {
        const wrapper = mount(RouteAnnouncer);
        const region = wrapper.get('[aria-live="polite"][aria-atomic="true"]');

        fire('/a');
        await nextTick();
        await nextTick();
        expect(region.text()).toBe('');

        fire('/b');
        await nextTick();
        await nextTick();
        expect(region.text()).toBe('Tickets – SXLan');

        document.title = 'Other';
        fire('/b');
        await nextTick();
        await nextTick();
        expect(region.text()).toBe('Tickets – SXLan');
    });
});
