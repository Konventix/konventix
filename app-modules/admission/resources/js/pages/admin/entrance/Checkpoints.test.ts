// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Checkpoints from './Checkpoints.vue';

/**
 * D-ADM-09 (#620): the Checkpoints tab says where on the plan each door
 * stands, links the plan view turned to the station, says "no longer on the
 * plan" once the station left, and points at a gap between a pickup station
 * and the pickup switch — the first case with a one-click fix that sends the
 * door's whole form, station included.
 */
const sent = vi.hoisted(() => ({ calls: [] as Array<[string, unknown]> }));

vi.mock('@/routes/admin/events/seating', () => ({
    plan: (
        args: { event: string },
        options?: { query?: Record<string, string> },
    ) => ({
        url: `/admin/events/${args.event}/seating/plan${
            options?.query ? `?${new URLSearchParams(options.query)}` : ''
        }`,
    }),
}));
vi.mock('@/routes/admin/events/entrance/checkpoints', () => ({
    store: (event: string) => ({
        url: `/admin/events/${event}/entrance/checkpoints`,
    }),
    update: (args: { event: string; checkpoint: string }) => ({
        url: `/admin/events/${args.event}/entrance/checkpoints/${args.checkpoint}`,
    }),
    destroy: (args: { event: string; checkpoint: string }) => ({
        url: `/admin/events/${args.event}/entrance/checkpoints/${args.checkpoint}`,
    }),
}));
vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    useForm: (initial: Record<string, unknown>) => {
        let transformer: (data: Record<string, unknown>) => unknown = (data) =>
            data;
        const form = reactive({
            ...initial,
            errors: {} as Record<string, string>,
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            transform(callback: typeof transformer) {
                transformer = callback;

                return form;
            },
            put(url: string) {
                sent.calls.push([url, transformer({ ...form })]);
            },
            post: vi.fn(),
            delete: vi.fn(),
        });

        return form;
    },
}));

type Row = Konventix.Admission.Data.CheckpointRowData;
type Station = Konventix.Admission.Data.StationData;

const station = (overrides: Partial<Station> = {}): Station => ({
    id: 'st1',
    name: 'Einlass Nord',
    type: 'checkin',
    typeLabel: 'Check-in',
    onPlan: true,
    ...overrides,
});

const row = (overrides: Partial<Row> = {}): Row => ({
    id: 'c1',
    name: 'North gate',
    deviceCount: 0,
    checkInCount: 0,
    deletable: true,
    handsOverPickups: false,
    stationId: null,
    station: null,
    pickupHint: null,
    lanes: [],
    ...overrides,
});

function mountTab(checkpoints: Row[], stations: Station[] = []) {
    return mount(Checkpoints, {
        props: {
            tabs: { eventId: 'ev1', eventName: 'SXLan', tabs: [] } as never,
            checkpoints,
            stations,
        },
        global: {
            mocks: { $t: (key: string) => key },
            stubs: {
                EntranceTabs: { template: '<div><slot /></div>' },
                RowActions: true,
                Dialog: true,
                Badge: { template: '<span><slot /></span>' },
            },
        },
    });
}

beforeEach(() => {
    sent.calls.length = 0;
});

describe('the station column', () => {
    it('says "No station" for a door without one', () => {
        const cell = mountTab([row()]).get('[data-test="station-cell"]');

        expect(cell.text()).toBe('No station');
        expect(cell.find('a').exists()).toBe(false);
    });

    it('names the station and links the plan view turned to it', () => {
        const cell = mountTab(
            [row({ stationId: 'st1', station: station() })],
            [station()],
        ).get('[data-test="station-cell"]');

        expect(cell.text()).toContain('Einlass Nord');
        expect(cell.text()).toContain('Check-in');
        expect(cell.get('[data-test="station-link"]').attributes('href')).toBe(
            '/admin/events/ev1/seating/plan?station=st1',
        );
    });

    it('says "No longer on the plan" and offers no link once the station left', () => {
        const wrapper = mountTab([
            row({
                stationId: 'st1',
                station: station({ onPlan: false }),
            }),
            row({ id: 'c2', stationId: 'st2', station: null }),
        ]);
        const cells = wrapper.findAll('[data-test="station-cell"]');

        expect(cells[0].text()).toContain('Einlass Nord');
        expect(cells[0].text()).toContain('No longer on the plan');
        expect(cells[1].text()).toBe('No longer on the plan');
        expect(wrapper.find('[data-test="station-link"]').exists()).toBe(false);
    });
});

describe('the pickup hints', () => {
    it('offers one click for a pickup station whose devices cannot hand over, and sends the whole form', async () => {
        const wrapper = mountTab([
            row({
                stationId: 'st1',
                station: station({ type: 'pickup', typeLabel: 'Pickup point' }),
                pickupHint: 'station_without_switch',
            }),
        ]);

        await wrapper.get('[data-test="hint-hand-over"]').trigger('click');

        expect(sent.calls).toEqual([
            [
                '/admin/events/ev1/entrance/checkpoints/c1',
                {
                    name: 'North gate',
                    handsOverPickups: true,
                    stationId: 'st1',
                },
            ],
        ]);
    });

    it('only tells a door that hands over pickups it stands at no pickup station', () => {
        const wrapper = mountTab([
            row({
                handsOverPickups: true,
                pickupHint: 'switch_without_station',
            }),
        ]);

        expect(
            wrapper.find('[data-test="hint-switch-without-station"]').exists(),
        ).toBe(true);
        expect(wrapper.find('[data-test="hint-hand-over"]').exists()).toBe(
            false,
        );
    });

    it('shows no hint where the station and the switch agree', () => {
        const wrapper = mountTab([row()]);

        expect(wrapper.find('[data-test^="hint-"]').exists()).toBe(false);
    });
});
