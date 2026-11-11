// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import BotGuardFields from './BotGuardFields.vue';

const guard = {
    stamp: '1700000000.abc.def',
    honeypot: 'homepage',
    stampField: 'signup_stamp',
};

const mountFields = (props: { guard: typeof guard | null; error?: string }) =>
    mount(BotGuardFields, {
        props,
        global: { mocks: { $t: (key: string) => key } },
    });

describe('BotGuardFields', () => {
    it('renders nothing while the guard is off', () => {
        expect(mountFields({ guard: null }).html()).toBe('<!--v-if-->');
    });

    it('carries the stamp in a hidden field and an empty honeypot nobody can reach', () => {
        const wrapper = mountFields({ guard });

        const stamp = wrapper.get('input[name="signup_stamp"]');
        expect(stamp.attributes('type')).toBe('hidden');
        expect((stamp.element as HTMLInputElement).value).toBe(guard.stamp);

        const honeypot = wrapper.get('input[name="homepage"]');
        expect((honeypot.element as HTMLInputElement).value).toBe('');
        expect(honeypot.attributes('tabindex')).toBe('-1');
        expect(honeypot.attributes('autocomplete')).toBe('off');
        expect(honeypot.element.closest('[aria-hidden="true"]')).not.toBeNull();
    });

    it('shows a refusal under the form', () => {
        const wrapper = mountFields({
            guard,
            error: 'We could not complete your sign-up.',
        });

        expect(wrapper.text()).toContain('We could not complete your sign-up.');
    });
});
