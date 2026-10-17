// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: {
            cookies: {
                functional: true,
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

vi.mock('@/routes/policies', () => ({
    show: (slug: string) => ({ url: `/policies/${slug}` }),
}));

import CookieSettings from './cookie-settings.vue';

describe('cookie-settings', () => {
    it('links the privacy policy', () => {
        const wrapper = mount(CookieSettings, {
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

        const link = wrapper
            .findAll('a')
            .find((a) => a.text() === 'Read the privacy policy');

        expect(link?.attributes('href')).toMatch(/\/policies\/privacy$/);
        expect(wrapper.text()).toContain('session');
    });
});
