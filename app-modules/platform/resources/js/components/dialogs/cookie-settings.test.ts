// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

const state = vi.hoisted(() => ({ privacyUrl: null as string | null }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: {
            cookies: {
                functional: true,
                privacyUrl: state.privacyUrl,
                declared: {
                    necessary: [
                        { name: 'session', purpose: 'Login', lifetime: '2h' },
                    ],
                    functional: [],
                },
            },
        },
    }),
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        processing: false,
        post: vi.fn(),
    }),
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

import CookieSettings from './cookie-settings.vue';

function render() {
    return mount(CookieSettings, {
        props: { open: true },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                Dialog: { template: '<div><slot /></div>' },
                DialogContent: { template: '<div><slot /></div>' },
                DialogHeader: { template: '<div><slot /></div>' },
                DialogFooter: { template: '<div><slot /></div>' },
                DialogTitle: { template: '<div><slot /></div>' },
                DialogDescription: { template: '<div><slot /></div>' },
            },
        },
    });
}

describe('cookie-settings', () => {
    it('links the privacy policy when the brand has one', () => {
        state.privacyUrl = '/policies/privacy';
        const wrapper = render();

        const link = wrapper
            .findAll('a')
            .find((a) => a.text() === 'Read the privacy policy');

        expect(link?.attributes('href')).toBe('/policies/privacy');
        expect(wrapper.text()).toContain('session');
    });

    it('renders no privacy link without a readable policy', () => {
        state.privacyUrl = null;
        const wrapper = render();

        expect(wrapper.text()).not.toContain('Read the privacy policy');
        expect(wrapper.text()).toContain('session');
    });
});
