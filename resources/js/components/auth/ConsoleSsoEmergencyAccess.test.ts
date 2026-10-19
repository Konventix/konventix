// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import ConsoleSsoEmergencyAccess from './ConsoleSsoEmergencyAccess.vue';

const page = vi.hoisted(() => ({
    props: { errors: {} as Record<string, string> },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

function mountAccess(collapsed: boolean) {
    return mount(ConsoleSsoEmergencyAccess, {
        props: { collapsed },
        slots: {
            default: '<form data-test="password-form">password form</form>',
        },
        global: { mocks: { $t: (key: string) => key } },
        attachTo: document.body,
    });
}

describe('ConsoleSsoEmergencyAccess', () => {
    it('renders the password form as it is without SSO only', () => {
        const wrapper = mountAccess(false);

        expect(wrapper.find('[data-test="password-form"]').exists()).toBe(true);
        expect(wrapper.text()).not.toContain('Emergency access');
    });

    it('shows the "Emergency access" trigger label while collapsed', () => {
        expect(mountAccess(true).get('button').text()).toContain(
            'Emergency access',
        );
    });

    it('hides the password form behind "Emergency access" under SSO only', async () => {
        const wrapper = mountAccess(true);

        expect(wrapper.find('[data-test="password-form"]').exists()).toBe(
            false,
        );

        await wrapper.find('button').trigger('click');

        expect(wrapper.find('[data-test="password-form"]').exists()).toBe(true);
    });

    it('starts open when the password form came back with an error', () => {
        page.props.errors = {
            email: 'These credentials do not match our records.',
        };

        expect(
            mountAccess(true).find('[data-test="password-form"]').exists(),
        ).toBe(true);

        page.props.errors = {};
    });
});
