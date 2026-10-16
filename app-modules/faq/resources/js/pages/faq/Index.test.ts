// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({
    trans: (key: string) => key,
    transChoice: (key: string) => key,
}));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));
vi.mock('vue-sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

vi.mock('@/routes/faq', () => ({ index: () => ({ url: '/help' }) }));

import Index from './Index.vue';

describe('help page empty states', () => {
    it('says the page is empty only without a search term', () => {
        const wrapper = mount(Index, { props: { categories: [], query: '' } });

        expect(wrapper.text()).toContain('No questions here yet.');
        expect(wrapper.text()).not.toContain('Nothing found');
    });

    it('reports no hits for a searched term and links back to the help page', () => {
        const wrapper = mount(Index, {
            props: { categories: [], query: 'xyz' },
        });

        expect(wrapper.text()).not.toContain('No questions here yet.');
        expect(wrapper.text()).toContain('Nothing found for this search.');
        expect(wrapper.find('a[href="/help"]').exists()).toBe(true);
    });

    it('builds the search form action from the route', () => {
        const wrapper = mount(Index, { props: { categories: [], query: '' } });

        expect(wrapper.find('form[role="search"]').attributes('action')).toBe(
            '/help',
        );
    });
});
