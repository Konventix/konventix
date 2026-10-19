// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { selectOption } from './selectOption';
import TriStateSwitch from './TriStateSwitch.vue';

const mountSwitch = (props: Record<string, unknown> = {}) =>
    mount(TriStateSwitch, {
        props: {
            id: 'social-steam-login',
            label: 'Log in',
            inheritLabel: 'Default (configuration: on)',
            modelValue: null,
            ...props,
        },
        global: {
            mocks: { $t: (key: string) => key },
            // NativeSelect asks for the SSR context; none exists in jsdom.
            provide: { [Symbol.for('v-scx')]: undefined },
        },
    });

/**
 * #533: "Standard (Konfiguration: an) / an / aus" as one control. The model
 * is typed — null inherits — never the strings a select would hand back.
 */
describe('TriStateSwitch', () => {
    it('offers the inherited value first, then on and off', () => {
        const options = mountSwitch().findAll('option');

        expect(options.map((option) => option.text())).toEqual([
            'Default (configuration: on)',
            'On',
            'Off',
        ]);
    });

    it('emits true, false and null', async () => {
        const wrapper = mountSwitch();

        await selectOption(wrapper.find('select'), 1);
        await selectOption(wrapper.find('select'), 2);
        await selectOption(wrapper.find('select'), 0);

        expect(wrapper.emitted('update:modelValue')).toEqual([
            [true],
            [false],
            [null],
        ]);
    });

    it('labels the select and passes disabled and the hint through', () => {
        const wrapper = mountSwitch({
            disabled: true,
            hint: 'Sign-up needs log-in.',
        });
        const select = wrapper.find('select');

        expect(wrapper.find('label').attributes('for')).toBe(
            'social-steam-login',
        );
        expect(select.attributes('id')).toBe('social-steam-login');
        expect(select.attributes('disabled')).toBeDefined();
        expect(select.attributes('aria-describedby')).toBe(
            'social-steam-login-hint',
        );
        expect(wrapper.find('#social-steam-login-hint').text()).toBe(
            'Sign-up needs log-in.',
        );
    });
});
