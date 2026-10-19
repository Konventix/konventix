// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

let props: Record<string, unknown> = {};
let url = '/';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        usePage: () => ({ props, url }),
        Form: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h(
                        'form',
                        { 'data-test': 'resend' },
                        slots.default?.({
                            processing: false,
                            wasSuccessful: false,
                        }),
                    ),
        }),
        Link: defineComponent({
            props: { href: { type: Object, default: () => ({ url: '' }) } },
            setup:
                (p, { slots }) =>
                () =>
                    h(
                        'a',
                        { href: (p.href as { url: string }).url },
                        slots.default?.(),
                    ),
        }),
    };
});

vi.mock('@/routes/verification', () => ({
    default: {
        notice: () => ({ url: '/email/verify', method: 'get' }),
        send: {
            form: () => ({
                action: '/email/verification-notification',
                method: 'post',
            }),
        },
    },
}));

vi.mock('@/components/ui/button', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Button: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('div', slots.default?.()),
        }),
    };
});

import EmailVerificationBanner from './EmailVerificationBanner.vue';

const mountBanner = () =>
    mount(EmailVerificationBanner, {
        global: { mocks: { $t: (key: string) => key } },
    });

describe('EmailVerificationBanner', () => {
    beforeEach(() => {
        props = { emailVerified: true, emailUndeliverable: false };
        url = '/';
    });

    it('stays quiet for a verified account', () => {
        expect(mountBanner().find('[role="status"]').exists()).toBe(false);
    });

    it('offers a resend for an unverified account', () => {
        props = { emailVerified: false, emailUndeliverable: false };

        const wrapper = mountBanner();

        expect(wrapper.text()).toContain(
            'Please confirm your email address to unlock every feature.',
        );
        expect(wrapper.find('[data-test="resend"]').exists()).toBe(true);
    });

    it('tells a marked account its address cannot be reached and links the form instead of a resend', () => {
        props = { emailVerified: false, emailUndeliverable: true };

        const wrapper = mountBanner();

        expect(wrapper.text()).toContain(
            'Your email address cannot be reached.',
        );
        expect(wrapper.find('[data-test="resend"]').exists()).toBe(false);
        expect(wrapper.get('a').attributes('href')).toBe('/email/verify');
    });

    it('hides itself on the form page for a marked account', () => {
        props = { emailVerified: false, emailUndeliverable: true };
        url = '/email/verify?status=x';

        expect(mountBanner().find('[role="status"]').exists()).toBe(false);
    });
});
