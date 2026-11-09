// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ClientVersionField from './ClientVersionField.vue';

const mountField = (props: Record<string, unknown>) =>
    mount(ClientVersionField, {
        props: { id: 'v', mode: 'latest', version: '', ...props },
        global: {
            mocks: {
                $t: (key: string, replacements: Record<string, string> = {}) =>
                    Object.entries(replacements).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });

describe('ClientVersionField', () => {
    it('offers latest and a specific version for a game, not "like the game"', () => {
        const options = mountField({})
            .findAll('option')
            .map((option) => option.attributes('value'));

        expect(options).toEqual(['latest', 'specific']);
    });

    it('offers "like the game" for a server and names the game\'s version', () => {
        const wrapper = mountField({
            allowGame: true,
            mode: 'game',
            gameVersion: '26.3',
        });

        expect(
            wrapper
                .findAll('option')
                .map((option) => option.attributes('value')),
        ).toEqual(['game', 'latest', 'specific']);
        expect(wrapper.text()).toContain('Like the game (26.3)');
    });

    it('shows the text field only for a specific version', async () => {
        const wrapper = mountField({});

        expect(wrapper.find('input').exists()).toBe(false);

        await wrapper.setProps({ mode: 'specific', version: '26.3' });

        expect(wrapper.find('input').element.value).toBe('26.3');
    });

    it('reports the chosen mode', async () => {
        const wrapper = mountField({});

        await wrapper.find('select').setValue('specific');

        expect(wrapper.emitted('update:mode')?.[0]).toEqual(['specific']);
    });
});
