// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import NativeSelect from './NativeSelect.vue';

/**
 * GitLab #453: a native <select> is as wide as its longest <option> unless
 * told otherwise, which pushed a shop card past a phone viewport. The shared
 * select never outgrows its column, and keeps `v-model`'s typed values.
 */
const longLabel = 'Tasse - 15,00 EUR keine USt. berechnet (§ 19 UStG) '.repeat(4);

describe('NativeSelect', () => {
    it('never outgrows its column', () => {
        const wrapper = mount(NativeSelect, {
            slots: { default: () => h('option', { value: 'a' }, longLabel) },
        });
        const classes = wrapper.find('select').classes();

        expect(classes).toEqual(
            expect.arrayContaining(['w-full', 'min-w-0', 'max-w-full']),
        );
    });

    it('passes id, name, disabled and aria attributes to the select', () => {
        const wrapper = mount(NativeSelect, {
            attrs: {
                id: 'x',
                name: 'n',
                disabled: true,
                'aria-label': 'Pick',
                class: 'sm:w-auto',
            },
        });
        const select = wrapper.find('select');

        expect(select.attributes('id')).toBe('x');
        expect(select.attributes('name')).toBe('n');
        expect(select.attributes('aria-label')).toBe('Pick');
        expect(select.element.disabled).toBe(true);
        expect(select.classes()).toContain('sm:w-auto');
    });

    it('keeps typed option values with v-model', async () => {
        const chosen = ref<number | null>(1);
        const Host = defineComponent({
            components: { NativeSelect },
            setup: () => ({ chosen }),
            template: `<NativeSelect v-model="chosen">
                <option :value="1">one</option>
                <option :value="2">two</option>
                <option :value="null">none</option>
            </NativeSelect>`,
        });
        const wrapper = mount(Host);
        const select = wrapper.find('select');

        expect(select.element.selectedIndex).toBe(0);

        await select.setValue(2);
        expect(chosen.value).toBe(2);

        (select.element as HTMLSelectElement).selectedIndex = 2;
        await select.trigger("change");
        expect(chosen.value).toBeNull();

        chosen.value = 1;
        await wrapper.vm.$nextTick();
        expect(select.element.selectedIndex).toBe(0);
    });

    it('leaves a select without v-model alone', async () => {
        const seen: string[] = [];
        const wrapper = mount(NativeSelect, {
            attrs: {
                value: 'b',
                onChange: (event: Event) =>
                    seen.push((event.target as HTMLSelectElement).value),
            },
            slots: {
                default: () => [
                    h('option', { value: 'a' }, 'A'),
                    h('option', { value: 'b' }, 'B'),
                ],
            },
        });

        expect(wrapper.find('select').element.value).toBe('b');
        await wrapper.find('select').setValue('a');
        expect(seen).toEqual(['a']);
    });
});
