// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { h } from 'vue';
import BlockComposer from './BlockComposer.vue';

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: () => null,
}));

// Reka's menus need a layout engine; render their slots inline instead.
const { passthrough } = vi.hoisted(() => ({
    passthrough: (tag: string) => ({
        inheritAttrs: false,
        emits: ['select'],
        setup:
            (
                _: unknown,
                { slots, attrs, emit }: { slots: any; attrs: any; emit: any },
            ) =>
            () =>
                h(
                    tag,
                    { ...attrs, onClick: () => emit('select') },
                    slots.default?.(),
                ),
    }),
}));

vi.mock('@/components/ui/dropdown-menu', () => ({
    DropdownMenu: passthrough('div'),
    DropdownMenuContent: passthrough('div'),
    DropdownMenuItem: passthrough('button'),
    DropdownMenuSub: passthrough('div'),
    DropdownMenuSubContent: passthrough('div'),
    DropdownMenuSubTrigger: passthrough('div'),
    DropdownMenuTrigger: passthrough('div'),
}));

const types = ['a', 'b', 'c', 'd'].map((key) => ({
    key,
    label: key.toUpperCase(),
    module: 'platform',
    editorComponent: 'none',
    defaultData: {},
})) as never;

function blocks(...keys: string[]) {
    return keys.map((type) => ({ type, data: { title: `T-${type}` } }));
}

function mountComposer(keys = ['a', 'b', 'c', 'd']) {
    return mount(BlockComposer, {
        props: {
            modelValue: blocks(...keys),
            types,
            errors: {},
            context: { options: {} } as never,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: { Card: false },
        },
    });
}

function lastOrder(wrapper: ReturnType<typeof mountComposer>): string[] {
    const events = wrapper.emitted('update:modelValue') ?? [];

    return (events.at(-1)?.[0] as { type: string }[]).map((b) => b.type);
}

function menuItem(
    wrapper: ReturnType<typeof mountComposer>,
    card: number,
    text: string,
) {
    const item = wrapper
        .findAll('[draggable="true"]')
        [card].findAll('button')
        .find((b) => b.text() === text);

    expect(item, text).toBeDefined();

    return item!;
}

describe('BlockComposer reordering (#647)', () => {
    it('moves a block to the top and bottom from its menu', async () => {
        const wrapper = mountComposer();

        await menuItem(wrapper, 2, 'Move to top').trigger('click');
        expect(lastOrder(wrapper)).toEqual(['c', 'a', 'b', 'd']);

        await menuItem(wrapper, 1, 'Move to bottom').trigger('click');
        expect(lastOrder(wrapper)).toEqual(['a', 'c', 'd', 'b']);
    });

    it('moves a block one step up or down', async () => {
        const wrapper = mountComposer();

        await menuItem(wrapper, 1, 'Move down').trigger('click');
        expect(lastOrder(wrapper)).toEqual(['a', 'c', 'b', 'd']);

        await menuItem(wrapper, 3, 'Move up').trigger('click');
        expect(lastOrder(wrapper)).toEqual(['a', 'b', 'd', 'c']);
    });

    it('moves a block to an arbitrary position in two actions', async () => {
        const wrapper = mountComposer();

        await menuItem(wrapper, 0, '3').trigger('click');

        expect(lastOrder(wrapper)).toEqual(['b', 'c', 'a', 'd']);
    });

    it('keeps arrow keys and adds Home/End on the handle', async () => {
        const wrapper = mountComposer();
        const handle = (card: number) =>
            wrapper.findAll('button[aria-describedby]')[card];

        await handle(1).trigger('keydown', { key: 'ArrowDown' });
        expect(lastOrder(wrapper)).toEqual(['a', 'c', 'b', 'd']);

        await handle(3).trigger('keydown', { key: 'Home' });
        expect(lastOrder(wrapper)).toEqual(['d', 'a', 'b', 'c']);

        await handle(0).trigger('keydown', { key: 'End' });
        expect(lastOrder(wrapper)).toEqual(['b', 'c', 'd', 'a']);
    });

    it('folds blocks into titled rows in the sort view without unmounting them', async () => {
        const wrapper = mountComposer();
        const toggle = wrapper.get('[data-test="sort-view-toggle"]');

        expect(wrapper.text()).not.toContain('T-a');

        await toggle.trigger('click');

        expect(wrapper.text()).toContain('T-a');
        expect(toggle.attributes('aria-pressed')).toBe('true');
        // Hidden, not removed: the editors keep their field state.
        expect(
            wrapper
                .findAll('[draggable="true"] > div')
                .filter((el) =>
                    el.attributes('style')?.includes('display: none'),
                ).length,
        ).toBe(4);
    });

    it('keeps the sort view rows usable on a phone: edit and remove move into the row menu (#647)', async () => {
        const wrapper = mountComposer();
        const toggle = wrapper.get('[data-test="sort-view-toggle"]');

        await toggle.trigger('click');

        const row = wrapper.findAll('[draggable="true"]')[1];
        const iconButton = (label: string) =>
            row
                .findAll('button')
                .find((b) => b.attributes('aria-label') === label);

        // The icons are desktop-only in the sort view; the menu carries both.
        expect(iconButton('Edit block :number')?.classes()).toContain('hidden');
        expect(iconButton('Remove block :number')?.classes()).toContain(
            'hidden',
        );
        expect(row.get('[data-test="menu-edit"]').classes()).toContain(
            'sm:hidden',
        );

        await row.get('[data-test="menu-remove"]').trigger('click');
        expect(lastOrder(wrapper)).toEqual(['a', 'c', 'd']);

        await wrapper
            .findAll('[draggable="true"]')[0]
            .get('[data-test="menu-edit"]')
            .trigger('click');
        expect(toggle.attributes('aria-pressed')).toBe('false');
    });

    it('offers no sort view for a single block', () => {
        const wrapper = mountComposer(['a']);

        expect(wrapper.find('[data-test="sort-view-toggle"]').exists()).toBe(
            false,
        );
    });
});
