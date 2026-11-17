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
    registrantUsername: null,
    quantity: 2,
    seatingMode: 'assign' as const,
    categoryNames: ['Standard'],
    createdAt: null,
    partial: false,
    isRowTicket: false,
    admissions: [],
};
const ben = { ...anna, id: 'c2', registrationId: 'r2', registrantName: 'Ben' };
const clan = {
    ...anna,
    id: 'c3',
    registrationId: 'r3',
    registrantName: 'Clan',
    registrantUsername: null,
    seatingMode: 'pick' as const,
    isRowTicket: true,
};

const move = vi.hoisted(() => ({
    props: [] as Record<string, unknown>[],
}));

const RowMoveDialog = defineComponent({
    props: ['open', 'eventId', 'claimId', 'title', 'people'],
    setup(props) {
        return () => {
            move.props.push({ ...props });

            return h('div', { 'data-test': 'move-dialog' });
        };
    },
});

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
            rowTickets: [],
            ...props,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                EventPlanEmbed,
                PlaceClaimDialog,
                RowMoveDialog,
                RowTicketsPanel: defineComponent({
                    props: ['rowTickets'],
                    template:
                        '<p data-test="row-tickets-panel">{{ rowTickets.length }}</p>',
                }),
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
    move.props.length = 0;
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

/**
 * #613 (ADR-0090 §7.4): the "Row tickets" tab beside the claims, and a row
 * ticket in the table, which is moved to a row rather than seated place by
 * place.
 */
describe('Unplaced: the Row tickets tab (#613)', () => {
    it('adds the row tickets beside the claims and shows them on their tab', async () => {
        const wrapper = mountPage({ rowTickets: [{ claimId: 'c3' }] });

        expect(
            wrapper
                .findAll('[role="tab"]')
                .map((tab) => tab.text().replace(/\s+/g, ' ')),
        ).toEqual(['Seat claims (2)', 'Row tickets (1)']);
        expect(wrapper.find('[data-test="row-tickets-panel"]').exists()).toBe(
            false,
        );

        await wrapper
            .get('[data-test="seat-assignment-tab-rows"]')
            .trigger('click');

        expect(wrapper.get('[data-test="row-tickets-panel"]').text()).toBe('1');
        expect(shown(wrapper, '#seat-assignment-panel-claims')).toBe(false);
    });

    it("moves a row ticket from the table instead of seating it, and keeps it out of the plan's choice", async () => {
        const wrapper = mountPage({ claims: [anna, ben, clan] });

        const actions = table.columns.at(-1)!.cell!({ row: { original: clan } })
            .props.actions;
        actions[0].onSelect();
        await wrapper.vm.$nextTick();

        expect(move.props.at(-1)).toMatchObject({ open: true, claimId: 'c3' });

        const offered = wrapper
            .get('[data-test="free-place"]')
            .findAll('option')
            .map((option) => option.text());

        expect(offered).toContain('Ben (×2)');
        expect(offered).not.toContain('Clan (×2)');
    });
});
