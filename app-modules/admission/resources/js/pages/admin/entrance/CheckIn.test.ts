// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type * as Columns from '../../../components/attendees/columns';
import CheckIn from './CheckIn.vue';

/**
 * F3c (D-RES-04): the door's check-in page hands the guest it has selected —
 * the ticket a scan resolved to, or the row whose seat was asked for — to the
 * panels other modules put in the `admission.entrance.check-in` slot. It
 * reads nothing of them, keeps the selection after the dialog is done, and
 * renders what the slot names, if anything.
 */
vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    router: { get: vi.fn() },
}));
vi.mock('@/composables/useDataTable', () => ({
    useDataTable: () => ({
        filters: { search: 'anna' },
        setSearch: vi.fn(),
        setPage: vi.fn(),
    }),
}));
vi.mock('@/components/admin/data-table', () => ({
    DataTable: defineComponent({ render: () => h('div') }),
    col: {},
}));
vi.mock('../../../components/attendees/columns', async () => {
    const real = await vi.importActual<typeof Columns>(
        '../../../components/attendees/columns',
    );

    return {
        ...real,
        attendeeColumns: (handlers: Record<string, (row: unknown) => void>) => {
            columnHandlers.latest = handlers;

            return [];
        },
    };
});

const columnHandlers = vi.hoisted(() => ({
    latest: {} as Record<string, (row: unknown) => void>,
}));
const panel = vi.hoisted(() => ({ props: [] as Record<string, unknown>[] }));

vi.mock('@/lib/moduleComponents', () => ({
    resolveRegisteredComponent: (name: string) =>
        name === 'resources/SeatLocatorPanel'
            ? defineComponent({
                  props: [
                      'eventId',
                      'kind',
                      'surface',
                      'available',
                      'subjectIds',
                      'subjectNames',
                      'heading',
                  ],
                  setup(props) {
                      return () => {
                          panel.props.push({ ...props });

                          return h('div', { 'data-test': 'panel' });
                      };
                  },
              })
            : null,
}));

const slot = {
    module: 'resources',
    component: 'resources/SeatLocatorPanel',
    props: {
        eventId: 'ev1',
        kind: 'admission',
        surface: 'admission-desk',
        available: true,
    },
};

const anna = {
    admissionId: 't1',
    reference: 'ABC123',
    holderUserId: 'u1',
    holderName: 'Anna Beispiel',
    canCheckIn: true,
    canCheckOut: false,
    owedDoorChecks: [],
    state: 'assigned',
};
const ben = {
    ...anna,
    admissionId: 't2',
    reference: 'DEF456',
    holderUserId: null,
    holderName: null,
};

function mountDesk(props: Record<string, unknown> = {}) {
    return mount(CheckIn, {
        props: {
            tabs: { tabs: [] } as never,
            event: { id: 'ev1', name: 'SXLan' },
            attendees: {
                data: [anna, ben] as never[],
                current_page: 1,
                last_page: 1,
                per_page: 10,
                total: 2,
                from: 1,
                to: 2,
            },
            filters: { search: 'a' },
            outsideEventDay: false,
            openAdmissionId: null,
            slots: [slot],
            ...props,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                EntranceTabs: { template: '<div><slot /></div>' },
                DataTableToolbar: true,
                CheckInDialog: true,
                CheckOutDialog: true,
                Dialog: true,
            },
        },
    });
}

const latest = (): Record<string, unknown> => panel.props.at(-1) ?? {};

beforeEach(() => {
    panel.props.length = 0;
});

describe('Admission check-in desk and the seat panel', () => {
    it('hands the panel nobody until a guest is selected', () => {
        mountDesk();

        expect(latest()).toMatchObject({
            eventId: 'ev1',
            kind: 'admission',
            available: true,
            subjectIds: [],
            subjectNames: {},
            heading: 'Seat of the guest',
        });
    });

    it('hands it the ticket a scan resolved to, named', () => {
        mountDesk({ openAdmissionId: 't1' });

        expect(latest()).toMatchObject({
            subjectIds: ['t1'],
            subjectNames: { t1: 'Anna Beispiel' },
        });
    });

    it('names a ticket nobody holds yet as the list does', () => {
        mountDesk({ openAdmissionId: 't2' });

        expect(latest()).toMatchObject({
            subjectIds: ['t2'],
            subjectNames: { t2: 'Unassigned' },
        });
    });

    it('selects the guest of a row whose seat was asked for, and the one a check-in opens', async () => {
        const wrapper = mountDesk();

        columnHandlers.latest.onShowSeat({ ...ben, name: 'Unassigned' });
        await wrapper.vm.$nextTick();

        expect(latest().subjectIds).toEqual(['t2']);

        columnHandlers.latest.onCheckIn({ ...anna, name: 'Anna Beispiel' });
        await wrapper.vm.$nextTick();

        expect(latest()).toMatchObject({
            subjectIds: ['t1'],
            subjectNames: { t1: 'Anna Beispiel' },
        });
    });

    it('keeps the selection when the dialog is done and the page reloads without the scan', async () => {
        const wrapper = mountDesk({ openAdmissionId: 't1' });

        await wrapper.setProps({ openAdmissionId: null });

        expect(latest().subjectIds).toEqual(['t1']);
    });

    it('renders no panel when no module fills the slot, or nobody ships the component', () => {
        expect(
            mountDesk({ slots: [] }).find('[data-test="panel"]').exists(),
        ).toBe(false);
        expect(
            mountDesk({
                slots: [{ module: 'x', component: 'x/Missing', props: {} }],
            })
                .find('[data-test="panel"]')
                .exists(),
        ).toBe(false);
    });
});
