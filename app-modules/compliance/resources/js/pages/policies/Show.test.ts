// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({ open: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<span />' },
}));

vi.mock('@/composables/useCookieSettingsDialog', () => ({
    useCookieSettingsDialog: () => ({ open: state.open }),
}));

import Show from './Show.vue';

const policy = {
    name: 'Privacy',
    slug: 'privacy',
    scope: 'brand' as const,
    version: '1.0',
    effectiveAt: null,
    requiresConsent: false,
    html: '<p>Text</p>',
};

const cookies = {
    necessary: [{ name: 'session', purpose: 'Login', lifetime: '2 hours' }],
    functional: [{ name: 'appearance', purpose: 'Theme', lifetime: '1 year' }],
};

function mountPage(props: Record<string, unknown>) {
    return mount(Show, {
        props: { policy, ...props },
        global: {
            mocks: {
                $t: (key: string) => key,
                $page: { props: { locale: 'en', contentLocale: 'en' } },
            },
        },
    });
}

describe('policies/Show cookies section', () => {
    it('lists both categories and opens the cookie dialog', async () => {
        const wrapper = mountPage({ cookieDeclarations: cookies });

        expect(wrapper.text()).toContain('Cookies on this site');
        expect(wrapper.text()).toContain('Necessary');
        expect(wrapper.text()).toContain('Functional (only with your consent)');
        expect(wrapper.text()).toContain('session');
        expect(wrapper.text()).toContain('appearance');

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Open cookie settings')!
            .trigger('click');

        expect(state.open).toHaveBeenCalledTimes(1);
    });

    it('shows no cookie section without the prop', () => {
        const wrapper = mountPage({});

        expect(wrapper.text()).not.toContain('Cookies on this site');
        expect(wrapper.find('button').exists()).toBe(false);
    });
});
