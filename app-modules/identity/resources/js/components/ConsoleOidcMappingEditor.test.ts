// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { silenceNativeSelectSsrWarning } from '../testing/silenceNativeSelectSsrWarning';
import ConsoleOidcMappingEditor from './ConsoleOidcMappingEditor.vue';

vi.mock('@/routes/admin/settings/console-sso/mappings', () => ({
    update: () => ({ url: '/admin/settings/console-sso/mappings' }),
}));
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

silenceNativeSelectSsrWarning();

const roles = [
    { id: 'r1', name: 'Admin', brandId: null, brandName: null },
    { id: 'r2', name: 'Crew', brandId: 'b1', brandName: 'SXLAN' },
];

function mountEditor(mappings: { group: string; roleId: string }[] = []) {
    return mount(ConsoleOidcMappingEditor, {
        props: { mappings, roles },
        global: {
            mocks: {
                $t: (key: string, params?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => params?.[name] ?? ''),
            },
        },
    });
}

describe('ConsoleOidcMappingEditor', () => {
    it('says nobody gets access while the mapping is empty, and adds a row', async () => {
        const wrapper = mountEditor();

        expect(
            wrapper.find('[data-test="console-oidc-no-mapping"]').exists(),
        ).toBe(true);

        const add = wrapper
            .findAll('button')
            .find((button) => button.text().includes('Add row'));
        await add!.trigger('click');

        expect(
            wrapper.findAll('[data-test="console-oidc-mapping-row"]'),
        ).toHaveLength(1);
    });

    it('offers every role with its brand', () => {
        const wrapper = mountEditor([{ group: 'crew', roleId: 'r2' }]);

        expect(
            wrapper.findAll('option').map((option) => option.text()),
        ).toEqual(['Admin (Operator)', 'Crew (SXLAN)']);
    });

    it('removes a row', async () => {
        const wrapper = mountEditor([{ group: 'crew', roleId: 'r2' }]);

        await wrapper
            .find('button[aria-label="Remove row 1"]')
            .trigger('click');

        expect(
            wrapper.findAll('[data-test="console-oidc-mapping-row"]'),
        ).toHaveLength(0);
    });

    it('starts a new row without a role and cannot save until one is chosen', async () => {
        const wrapper = mountEditor();
        const add = wrapper
            .findAll('button')
            .find((button) => button.text().includes('Add row'));
        await add!.trigger('click');

        const save = wrapper
            .findAll('button')
            .find((button) => button.text().includes('Save mapping'));

        expect(wrapper.find('option').text()).toBe('Choose a role');
        expect(
            (wrapper.find('select').element as HTMLSelectElement).value,
        ).toBe('');
        expect(save!.attributes('disabled')).toBeDefined();

        await wrapper.find('select').setValue('r1');

        expect(save!.attributes('disabled')).toBeUndefined();
    });
});
