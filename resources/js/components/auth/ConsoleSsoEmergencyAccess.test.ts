// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';

let props: Record<string, unknown> = {};

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props }),
}));

import ConsoleSsoEmergencyAccess from './ConsoleSsoEmergencyAccess.vue';

const mountEmergency = (collapsed: boolean) =>
    mount(ConsoleSsoEmergencyAccess, {
        props: { collapsed },
        slots: { default: '<form data-test="password-form"></form>' },
        global: { mocks: { $t: (key: string) => key } },
    });

describe('ConsoleSsoEmergencyAccess', () => {
    beforeEach(() => {
        props = { errors: {} };
    });

    it('shows the "Emergency access" trigger while collapsed, with the form behind it', () => {
        const wrapper = mountEmergency(true);

        expect(
            wrapper.find('[data-test="console-sso-emergency"]').exists(),
        ).toBe(true);
        expect(wrapper.text()).toContain('Emergency access');
        expect(wrapper.find('[data-test="password-form"]').exists()).toBe(
            false,
        );
    });

    it('renders its content as it is without SSO only', () => {
        const wrapper = mountEmergency(false);

        expect(wrapper.text()).not.toContain('Emergency access');
        expect(wrapper.find('[data-test="password-form"]').exists()).toBe(true);
    });
});
