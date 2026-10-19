// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

import CredentialField from './CredentialField.vue';

const mountField = (props: Record<string, unknown> = {}) =>
    mount(CredentialField, {
        props: {
            id: 'social-discord-client_secret',
            label: 'Client secret',
            secret: true,
            source: 'database',
            modelValue: '',
            clear: false,
            ...props,
        },
        global: { mocks: { $t: (key: string) => key } },
    });

/**
 * #533: write-only — the field never holds a stored value, it says where
 * the current one comes from, and "Remove" exists only for a stored one.
 */
describe('CredentialField', () => {
    it('says where the value comes from and never shows one', () => {
        const wrapper = mountField();

        expect(wrapper.find('[data-test="credential-source"]').text()).toBe(
            'Set (database)',
        );
        expect(wrapper.find('input').element.value).toBe('');
        expect(wrapper.find('input').attributes('type')).toBe('password');
    });

    it('offers Remove only for a value stored in the console', () => {
        expect(mountField().text()).toContain(
            'Remove — the configuration applies again',
        );
        expect(mountField({ source: 'environment' }).text()).not.toContain(
            'Remove — the configuration applies again',
        );
        expect(
            mountField({ source: 'none' })
                .find('[data-test="credential-source"]')
                .text(),
        ).toBe('Not set');
    });

    it('shows a client id as text and emits what is typed', async () => {
        const wrapper = mountField({ secret: false, source: 'environment' });

        expect(wrapper.find('input').attributes('type')).toBe('text');
        await wrapper.find('input').setValue('new-client');
        expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            'new-client',
        ]);
    });
});
