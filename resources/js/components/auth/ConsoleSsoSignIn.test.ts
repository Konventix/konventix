// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ConsoleSsoSignIn from './ConsoleSsoSignIn.vue';

const page = vi.hoisted(() => ({
    props: { errors: {} as Record<string, string> },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));
vi.mock('@/routes/console-oidc', () => ({
    redirect: () => ({ url: '/auth/oidc/redirect' }),
}));

function mountSignIn(
    sso: Partial<{
        buttonLabel: string;
        ssoOnly: boolean;
        available: boolean;
    }> = {},
) {
    return mount(ConsoleSsoSignIn, {
        props: {
            sso: {
                buttonLabel: 'Authentik',
                ssoOnly: false,
                available: true,
                ...sso,
            },
        },
        global: {
            mocks: {
                $t: (key: string, params?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => params?.[name] ?? ''),
            },
        },
    });
}

describe('ConsoleSsoSignIn', () => {
    it('links the button to the redirect route with the configured label', () => {
        const link = mountSignIn().find('a');

        expect(link.attributes('href')).toBe('/auth/oidc/redirect');
        expect(link.text()).toBe('Sign in with Authentik');
    });

    it('disables the button and explains why while the provider is unreachable', () => {
        const wrapper = mountSignIn({ available: false, ssoOnly: true });

        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.find('button').attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain(
            'Only emergency accounts can sign in with a password until it is back.',
        );
    });

    it('shows the refusal the callback left', () => {
        page.props.errors = {
            sso: 'No console access is set up for your account.',
        };

        expect(
            mountSignIn().find('[data-test="console-sso-error"]').text(),
        ).toBe('No console access is set up for your account.');

        page.props.errors = {};
    });
});
