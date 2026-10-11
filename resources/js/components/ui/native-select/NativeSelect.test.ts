// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { renderToString } from '@vue/server-renderer';
import { createSSRApp, defineComponent, h, ref } from 'vue';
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

    it('applies v-model.number and .trim without leaking an attribute', async () => {
        const count = ref<number | string>(1);
        const text = ref('a');
        const Host = defineComponent({
            components: { NativeSelect },
            setup: () => ({ count, text }),
            template: `<div>
                <NativeSelect id="n" v-model.number="count">
                    <option value="1">one</option>
                    <option value="2">two</option>
                </NativeSelect>
                <NativeSelect id="t" v-model.trim="text">
                    <option value="a">a</option>
                    <option value=" b ">b</option>
                </NativeSelect>
            </div>`,
        });
        const wrapper = mount(Host);

        await wrapper.find('#n').setValue('2');
        expect(count.value).toBe(2);
        await wrapper.find('#t').setValue(' b ');
        expect(text.value).toBe('b');
        expect(wrapper.find('#n').attributes('modelmodifiers')).toBeUndefined();
        expect(wrapper.find('#n').attributes('model-modifiers')).toBeUndefined();
    });
});

/**
 * compiler-ssr marks `selected` only on options written next to the v-model,
 * not on options that arrive through a slot, so a server-rendered brand page
 * showed the first option until hydration. NativeSelect marks the match
 * itself on the server.
 */
describe('NativeSelect server rendering', () => {
    const render = (template: string, setup: () => object) =>
        renderToString(
            createSSRApp(
                defineComponent({ components: { NativeSelect }, setup, template }),
            ),
        );

    it('marks the option of the bound value, numbers and null included', async () => {
        const html = await render(
            `<NativeSelect v-model="chosen">
                <option :value="1">one</option>
                <option :value="2">two</option>
                <option :value="null">none</option>
            </NativeSelect>`,
            () => ({ chosen: 2 }),
        );

        expect(html).toMatch(/<option[^>]*value="2"[^>]*selected/);
        expect(html).not.toMatch(/value="1"[^>]*selected/);

        const none = await render(
            `<NativeSelect v-model="chosen">
                <option :value="1">one</option>
                <option :value="null">none</option>
            </NativeSelect>`,
            () => ({ chosen: null }),
        );

        expect(none).toMatch(/<option[^>]*selected[^>]*>none/);
        expect(none).not.toMatch(/<option[^>]*selected[^>]*>one/);
    });

    it('reaches options inside v-for fragments and optgroups, and multiple', async () => {
        const html = await render(
            `<NativeSelect v-model="chosen">
                <optgroup label="g">
                    <option v-for="n in items" :key="n" :value="n">{{ n }}</option>
                </optgroup>
            </NativeSelect>
            <NativeSelect v-model="many" multiple>
                <option v-for="n in items" :key="n" :value="n">m{{ n }}</option>
            </NativeSelect>`,
            () => ({ chosen: 3, many: [1, 3], items: [1, 2, 3] }),
        );

        expect(html).toMatch(/value="3"[^>]*selected[^>]*>3</);
        expect(html).not.toMatch(/value="2"[^>]*selected/);
        expect(html).toMatch(/value="1"[^>]*selected[^>]*>m1</);
        expect(html).toMatch(/value="3"[^>]*selected[^>]*>m3</);
    });

    it('leaves a select without v-model unmarked', async () => {
        const html = await render(
            `<NativeSelect><option value="a">A</option></NativeSelect>`,
            () => ({}),
        );

        expect(html).not.toContain('selected');
    });
});
