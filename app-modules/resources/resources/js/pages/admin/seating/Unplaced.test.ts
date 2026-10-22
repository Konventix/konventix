// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Unplaced from './Unplaced.vue';

/**
 * F3c (D-RES-04): the seat assignment's plan. A tap on a free place offers
 * "Give this place to …"; "Assign this place…" opens the existing placement
 * dialog for that person with the place prefilled, while the table's row action
 * opens it without one. The plan writes nothing itself, and a viewer who may
 * not place is offered nothing.
 */
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
}));

const table = vi.hoisted(() => ({
    columns: [] as Array<{
        cell?: (context: { row: { original: unknown } }) => {
            props: { actions: { onSelect: () => void }[] };
        };
    }>,
}));
vi.mock('@/components/admin/data-table', () => {
    const column = (extra: Record<string, unknown> = {}) => ({ ...extra });

    return {
        DataTable: defineComponent({
            props: ['columns', 'data'],
            setup(props) {
                return () => {
                    table.columns = props.columns;

                    return h('div', { 'data-test': 'table' });
                };
            },
        }),
        col: {
            primary: column,
            text: column,
            number: column,
            badge: column,
            date: column,
            actions: (
                actions: (row: unknown) => unknown[],
            ): Record<string, unknown> => ({
                cell: ({ row }: { row: { original: unknown } }) => ({
                    props: { actions: actions(row.original) },
                }),
            }),
        },
    };
});

const dialog = vi.hoisted(() => ({
    props: [] as Record<string, unknown>[],
}));
const refresh = vi.hoisted(() => vi.fn());

const anna = {
    id: 'c1',
    registrationId: 'r1',
    registrationUrl: null,
    registrantName: 'Anna Beispiel',
    quantity: 2,
    seatingMode: 'assign' as const,
    categoryNames: ['Standard'],
    createdAt: null,
    partial: false,
    admissions: [],
};
const ben = { ...anna, id: 'c2', registrationId: 'r2', registrantName: 'Ben' };

/** The plan, reduced to what the page needs from it: a free place A-01 to tap and a taken one. */
const EventPlanEmbed = defineComponent({
    props: ['eventId', 'surface'],
    setup(props, { slots, expose }) {
        expose({ refreshOccupancy: refresh });

        return () =>
            h('div', { 'data-test': 'plan', 'data-surface': props.surface }, [
                h(
                    'div',
                    { 'data-test': 'free-place' },
                    slots['place-actions']?.({
                        place: { id: 'p1' },
                        occupancy: { state: 'free' },
                    }),
                ),
                h(
                    'div',
                    { 'data-test': 'taken-place' },
                    slots['place-actions']?.({
                        place: { id: 'p2' },
                        occupancy: { state: 'booked' },
                    }),
                ),
            ]);
    },
});

const PlaceClaimDialog = defineComponent({
    props: ['open', 'claim', 'canRelease', 'prefillPlaceId'],
    emits: ['update:open'],
    setup(props, { emit }) {
        return () => {
            dialog.props.push({ ...props });

            return h('button', {
                'data-test': 'dialog',
                'data-open': String(props.open),
                onClick: () => emit('update:open', false),
            });
        };
    },
});

function mountPage(props: Record<string, unknown> = {}) {
    return mount(Unplaced, {
        props: {
            event: { id: 'ev1', name: 'SXLan' },
            claims: [anna, ben],
            canPlace: true,
            canRelease: false,
            unpickedRowHolders: [],
            pendingRowTickets: [],
            ...props,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                EventPlanEmbed,
                PlaceClaimDialog,
                AdminPageHeader: true,
                UnpickedRowHoldersPanel: defineComponent({
                    props: ['holders'],
                    template:
                        '<p data-test="unpicked-panel">{{ holders.length }}</p>',
                }),
                PendingRowTicketsPanel: defineComponent({
                    props: ['tickets'],
                    template:
                        '<p data-test="pending-panel">{{ tickets.length }}</p>',
                }),
            },
        },
    });
}

const latestDialog = (): Record<string, unknown> => dialog.props.at(-1) ?? {};

beforeEach(() => {
    dialog.props.length = 0;
    refresh.mockClear();
});

describe('Unplaced: the plan above the table', () => {
    it('shows the plan of the event on its own surface while somebody waits', () => {
        const plan = mountPage().get('[data-test="plan"]');

        expect(plan.attributes('data-surface')).toBe('assign');
    });

    it('shows no plan when every claim has a seat', () => {
        expect(
            mountPage({ claims: [] }).find('[data-test="plan"]').exists(),
        ).toBe(false);
    });

    it('opens the dialog for the chosen person with the tapped place prefilled', async () => {
        const wrapper = mountPage();
        const free = wrapper.get('[data-test="free-place"]');

        await free.get('select').setValue('c2');
        await free.get('[data-test="assign-here"]').trigger('click');

        expect(latestDialog()).toMatchObject({
            open: true,
            claim: { id: 'c2' },
            prefillPlaceId: 'p1',
            canRelease: false,
        });
    });

    it('offers nothing for a place that is taken', () => {
        const wrapper = mountPage();

        expect(
            wrapper
                .get('[data-test="taken-place"]')
                .find('[data-test="place-assign"]')
                .exists(),
        ).toBe(false);
    });

    it('offers nothing to a viewer who may not place', () => {
        const wrapper = mountPage({ canPlace: false });

        expect(wrapper.find('[data-test="place-assign"]').exists()).toBe(false);
    });

    it('asks the plan for the occupancy again as soon as the dialog is done', async () => {
        const wrapper = mountPage();
        const free = wrapper.get('[data-test="free-place"]');

        await free.get('select').setValue('c1');
        await free.get('[data-test="assign-here"]').trigger('click');

        expect(refresh).not.toHaveBeenCalled();

        await wrapper.get('[data-test="dialog"]').trigger('click');

        expect(refresh).toHaveBeenCalledTimes(1);
    });
});

describe('Unplaced: the table stays the other way in', () => {
    it('opens the dialog from a row without a place, after a tap had prefilled one', async () => {
        const wrapper = mountPage();
        const free = wrapper.get('[data-test="free-place"]');

        await free.get('select').setValue('c1');
        await free.get('[data-test="assign-here"]').trigger('click');
        await wrapper.get('[data-test="dialog"]').trigger('click');

        const actions = table.columns.at(-1)!.cell!({ row: { original: ben } })
            .props.actions;
        actions[0].onSelect();
        await wrapper.vm.$nextTick();

        expect(latestDialog()).toMatchObject({
            open: true,
            claim: { id: 'c2' },
            prefillPlaceId: null,
        });
    });
});

/** A `v-show` panel is shown unless it carries `display: none`. */
const shown = (
    wrapper: ReturnType<typeof mountPage>,
    selector: string,
): boolean =>
    (wrapper.get(selector).element as HTMLElement).style.display !== 'none';

describe("Unplaced: the row tickets' tabs (#614)", () => {
    const holder = {
        admissionId: 't1',
        claimId: 'c9',
        rowId: 'r1',
        rowLabel: 'Reihe 1',
        groupName: null,
        holderName: null,
        buyerName: 'Käthe',
        registrationUrl: null,
        lastReminderAt: null,
    };

    it('shows no tab strip while no row ticket needs a look', () => {
        const wrapper = mountPage();

        expect(wrapper.find('[role="tablist"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="unpicked-panel"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.find('[data-test="unplaced-table"]').exists() ||
                wrapper.find('[data-test="table"]').exists(),
        ).toBe(true);
    });

    it('adds the two lists beside the claims, with their counts, and opens on the claims', () => {
        const wrapper = mountPage({
            unpickedRowHolders: [holder, { ...holder, admissionId: 't2' }],
            pendingRowTickets: [{ claimId: 'p1' }],
        });
        const tabs = wrapper.findAll('[role="tab"]');

        expect(tabs.map((tab) => tab.text().replace(/\s+/g, ' '))).toEqual([
            'Seat claims (2)',
            'Row tickets without a seat (2)',
            'Open row tickets (1)',
        ]);
        expect(tabs[0].attributes('aria-selected')).toBe('true');
        expect(shown(wrapper, '#seat-assignment-panel-claims')).toBe(true);
        expect(shown(wrapper, '#seat-assignment-panel-unpicked')).toBe(false);
    });

    it('shows one list at a time', async () => {
        const wrapper = mountPage({
            unpickedRowHolders: [holder],
            pendingRowTickets: [{ claimId: 'p1' }, { claimId: 'p2' }],
        });

        await wrapper
            .get('[data-test="seat-assignment-tab-pending"]')
            .trigger('click');

        expect(shown(wrapper, '#seat-assignment-panel-pending')).toBe(true);
        expect(wrapper.get('[data-test="pending-panel"]').text()).toBe('2');
        expect(shown(wrapper, '#seat-assignment-panel-claims')).toBe(false);
        expect(shown(wrapper, '#seat-assignment-panel-unpicked')).toBe(false);

        await wrapper
            .get('[data-test="seat-assignment-tab-unpicked"]')
            .trigger('click');

        expect(wrapper.get('[data-test="unpicked-panel"]').text()).toBe('1');
        expect(shown(wrapper, '#seat-assignment-panel-unpicked')).toBe(true);
        expect(shown(wrapper, '#seat-assignment-panel-pending')).toBe(false);
    });
});
