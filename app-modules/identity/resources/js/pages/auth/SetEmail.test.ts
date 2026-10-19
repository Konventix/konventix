// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Head: defineComponent({ setup: () => () => null }),
        Form: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h(
                        'form',
                        slots.default?.({ errors: {}, processing: false }),
                    ),
        }),
    };
});

vi.mock('@/routes/account-email', () => ({
    store: { form: () => ({ action: '/email', method: 'post' }) },
}));

vi.mock('@/routes', () => ({
    logout: { form: () => ({ action: '/logout', method: 'post' }) },
}));

import SetEmail from './SetEmail.vue';

const mountPage = (props: Record<string, unknown>) =>
    mount(SetEmail, {
        props: {
            variant: 'placeholder',
            maskedEmail: null,
            hasPassword: false,
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => values?.[name] ?? ''),
            },
        },
    });

describe('SetEmail', () => {
    it('explains the placeholder case', () => {
        const text = mountPage({}).get('[data-test="set-email-intro"]').text();

        expect(text).toContain('carried over without an email address');
    });

    it('names the masked address for an undeliverable one and says the sign-in changes for password accounts', () => {
        const text = mountPage({
            variant: 'undeliverable',
            maskedEmail: 'jo***@hochschule.example',
            hasPassword: true,
        })
            .get('[data-test="set-email-intro"]')
            .text();

        expect(text).toContain(
            'Emails to jo***@hochschule.example no longer arrive.',
        );
        expect(text).toContain(
            'You will sign in with the new address afterwards.',
        );
    });

    it('does not mention a changed sign-in for an account without a password', () => {
        const text = mountPage({
            variant: 'undeliverable',
            maskedEmail: 'jo***@fh.example',
            hasPassword: false,
        })
            .get('[data-test="set-email-intro"]')
            .text();

        expect(text).not.toContain(
            'You will sign in with the new address afterwards.',
        );
    });
});
