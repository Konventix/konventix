// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { PlanDocument } from './document';
import { newElement } from './document';
import PlanEditorToolbar from './PlanEditorToolbar.vue';
import PlanElementTree from './PlanElementTree.vue';
import PlanInspector from './PlanInspector.vue';
import { createPlanStore } from './usePlanStore';

/**
 * The editor's row surfaces (ADR-0090, D-RES-09): the toolbar's two row
 * buttons, the tree's list of rows — the keyboard path to selecting one — and
 * the inspector's row panel. Real buttons with names, `aria-pressed` for a
 * selected row, and nothing that needs a pointer.
 */
const global = {
    mocks: {
        $t: (key: string, replacements: Record<string, string> = {}) =>
            Object.entries(replacements).reduce(
                (text, [name, value]) => text.replace(`:${name}`, value),
                key,
            ),
        $tChoice: (key: string, count: number) => `${key} (${count})`,
    },
};

type RowState = Konventix.Resources.Data.SeatRowStateData;

function place(id: string, seatRowId: string | null = null) {
    return newElement('place', id, {
        ref: id.toUpperCase(),
        resourceTypeId: 'cat',
        seatRowId,
    });
}

function setup() {
    return createPlanStore({
        schema: 'konventix.plan/v1',
        elements: [place('a', 'r1'), place('b', 'r1'), place('c'), place('d')],
        seatRows: [{ id: 'r1', label: 'Reihe 3', groupsOnly: false }],
    } as PlanDocument);
}

function buttonNamed(wrapper: ReturnType<typeof mount>, name: string) {
    return wrapper
        .findAll('button')
        .find((button) => button.attributes('aria-label') === name);
}

describe('the toolbar', () => {
    it('offers Form row for two selected places and emits, Dissolve row only for a place in a row', async () => {
        const store = setup();
        const wrapper = mount(PlanEditorToolbar, {
            props: { store, snapStep: 100 },
            global,
        });
        const form = buttonNamed(wrapper, 'Form row (R)');
        const dissolve = buttonNamed(wrapper, 'Dissolve row');

        expect(form?.element.getAttribute('type')).toBe('button');
        expect(form?.attributes('disabled')).toBeDefined();
        expect(dissolve?.attributes('disabled')).toBeDefined();

        store.select(['c', 'd']);
        await wrapper.vm.$nextTick();

        expect(form?.attributes('disabled')).toBeUndefined();
        expect(dissolve?.attributes('disabled')).toBeDefined();

        await form?.trigger('click');
        expect(wrapper.emitted('form-row')).toHaveLength(1);

        store.select(['a']);
        await wrapper.vm.$nextTick();

        expect(form?.attributes('disabled')).toBeDefined();
        expect(dissolve?.attributes('disabled')).toBeUndefined();

        await dissolve?.trigger('click');
        expect(wrapper.emitted('dissolve-row')).toHaveLength(1);
    });
});

describe('the element tree', () => {
    it('lists the rows as buttons that select their places, pressed while exactly they are selected', async () => {
        const store = setup();
        const wrapper = mount(PlanElementTree, {
            props: {
                store,
                rowStates: { r1: { state: 'booked' } as RowState },
            },
            global,
        });
        const list = wrapper.get('[data-plan-row-list]');
        const button = list.get('button');

        expect(button.text()).toContain('Reihe 3');
        expect(button.text()).toContain('Booked');
        expect(button.attributes('aria-pressed')).toBe('false');

        await button.trigger('click');

        expect([...store.selection.value].sort()).toEqual(['a', 'b']);
        expect(button.attributes('aria-pressed')).toBe('true');
    });

    it('shows no row list for a plan without rows', () => {
        const store = createPlanStore({
            schema: 'konventix.plan/v1',
            elements: [place('a')],
            seatRows: [],
        } as PlanDocument);
        const wrapper = mount(PlanElementTree, { props: { store }, global });

        expect(wrapper.find('[data-plan-row-list]').exists()).toBe(false);
    });
});

describe('the inspector', () => {
    function inspector(
        store: ReturnType<typeof setup>,
        rowStates: Record<string, RowState> = {},
    ) {
        return mount(PlanInspector, {
            props: {
                store,
                planId: 'plan',
                categories: [],
                occupancy: { places: {} },
                canReserve: false,
                rowStates,
            },
            global,
        });
    }

    it('shows the row panel for a selection that is exactly a row, and edits its label and switch', async () => {
        const store = setup();
        const wrapper = inspector(store);

        store.select(['a', 'b']);
        await wrapper.vm.$nextTick();

        const panel = wrapper.get('[data-plan-inspector-row]');

        expect(panel.text()).toContain('Reihe 3');
        expect(panel.findAll('ol button').map((b) => b.text())).toEqual([
            '1.A',
            '2.B',
        ]);

        await panel.get('input#inspector-row-label').setValue('Clan Row');
        expect(store.document.value.seatRows[0].label).toBe('Clan Row');

        await panel.get('[role="checkbox"]').trigger('click');
        expect(store.document.value.seatRows[0].groupsOnly).toBe(true);

        // Label and switch are one undo step each, not a conflict.
        store.undo();
        store.undo();
        expect(store.document.value.seatRows[0]).toMatchObject({
            label: 'Reihe 3',
            groupsOnly: false,
        });
    });

    it('selects one place from the row panel, and says which row and position the place has', async () => {
        const store = setup();
        const wrapper = inspector(store);

        store.select(['a', 'b']);
        await wrapper.vm.$nextTick();
        await wrapper
            .get('[data-plan-inspector-row] ol button')
            .trigger('click');

        expect(store.selection.value).toEqual(['a']);

        const placeRow = wrapper.get('[data-plan-inspector-place-row]');

        expect(placeRow.text()).toContain('Position 1 of 2 in the row');
        expect(placeRow.text()).toContain('Reihe 3');
    });

    it('says a booked row is booked, by whom and under which group name', async () => {
        const store = setup();
        const wrapper = inspector(store, {
            r1: {
                state: 'booked',
                holderName: 'Berta',
                registrationUrl: '/admin/registrations/1',
                groupName: 'Clan X',
            } as RowState,
        });

        store.select(['a', 'b']);
        await wrapper.vm.$nextTick();

        const state = wrapper.get('[data-row-state]');

        expect(state.text()).toContain('Booked');
        expect(state.text()).toContain('Berta');
        expect(state.text()).toContain('Clan X');
        expect(state.get('a').attributes('href')).toBe(
            '/admin/registrations/1',
        );
        expect(wrapper.get('[data-row-booked-hint]').text()).toContain(
            'move the row ticket first',
        );
    });

    it('says nothing of a booking for an empty row', async () => {
        const store = setup();
        const wrapper = inspector(store);

        store.select(['a', 'b']);
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-row-state]').exists()).toBe(false);
        expect(wrapper.find('[data-row-booked-hint]').exists()).toBe(false);
    });

    it('asks the page to dissolve the row', async () => {
        const store = setup();
        const wrapper = inspector(store);

        store.select(['a', 'b']);
        await wrapper.vm.$nextTick();
        await wrapper
            .get('[data-plan-inspector-row] > button')
            .trigger('click');

        expect(wrapper.emitted('dissolve-row')).toEqual([['r1']]);
    });

    it('moves a place into another row from its own panel', async () => {
        const store = setup();
        const wrapper = inspector(store);

        store.select(['c']);
        await wrapper.vm.$nextTick();
        await wrapper.get('select#inspector-place-row').setValue('r1');

        expect(wrapper.emitted('assign-row')).toEqual([['r1']]);
    });
});
