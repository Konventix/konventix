// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';
import LabelStations from './LabelStations.vue';

/**
 * The Label stations tab (#655, label-station#3): the printer column shows the
 * client's report, reads a station that never reported as unknown, warns when
 * open jobs are not being printed, and the row controls post placement and
 * print-on-check-in to the right routes.
 */
const sent = vi.hoisted(() => ({
    posts: [] as Array<[string, unknown]>,
    forms: [] as Array<[string, unknown]>,
}));

vi.mock('@/routes/admin/events/entrance/label-stations', () => {
    const at = (args: { event: string; station: string }, tail: string) => ({
        url: `/admin/events/${args.event}/entrance/label-stations/${args.station}/${tail}`,
    });

    return {
        store: (event: string) => ({
            url: `/admin/events/${event}/entrance/label-stations`,
        }),
        place: (args: { event: string; station: string }) => at(args, 'place'),
        printOnCheckIn: (args: { event: string; station: string }) =>
            at(args, 'print-on-check-in'),
        revoke: (args: { event: string; station: string }) =>
            at(args, 'revoke'),
        testLabel: (args: { event: string; station: string }) =>
            at(args, 'test-label'),
    };
});
vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string, replacements: Record<string, string> = {}) =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string) => `at ${value}`,
    toInstant: (value: string) => value,
    toLocalDateTimeInput: (value: string) => value,
}));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    router: {
        post: (url: string, data: unknown) => sent.posts.push([url, data]),
        reload: vi.fn(),
    },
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
            post(url: string) {
                sent.forms.push([url, transformer({ ...form })]);
            },
        });

        return form;
    },
}));

type Row = Konventix.Admission.Data.LabelStationRowData;

const row = (overrides: Partial<Row> = {}): Row => ({
    id: 'st1',
    label: 'Einlass Nord',
    checkpointName: null,
    checkpointId: null,
    laneId: null,
    laneName: null,
    status: 'active',
    rotate: 90,
    printOnCheckIn: true,
    lastSeenAt: null,
    expiresAt: null,
    createdByName: null,
    createdAt: '2026-11-04T10:00:00+00:00',
    openJobs: 0,
    failedJobs: 0,
    lastFailure: null,
    clientVersion: null,
    printerState: null,
    labelsRemaining: null,
    statusDetail: null,
    statusReportedAt: null,
    warning: null,
    ...overrides,
});

function mountTab(stations: Row[]) {
    return mount(LabelStations, {
        props: {
            tabs: { eventId: 'ev1', eventName: 'SXLan', tabs: [] } as never,
            stations,
            checkpoints: [{ id: 'c1', name: 'North gate' }],
            lanes: [{ id: 'l1', name: 'Lane 1', checkpointId: 'c1' }],
            defaultExpiresAt: '2026-11-05T06:00:00+00:00',
            issued: null,
        },
        global: {
            mocks: {
                $t: (key: string, r: Record<string, string> = {}) =>
                    Object.entries(r).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
            stubs: {
                EntranceTabs: { template: '<div><slot /></div>' },
                RowActions: true,
                Dialog: true,
                DateTimeField: true,
                NativeSelect: {
                    props: ['modelValue'],
                    emits: ['update:modelValue'],
                    template:
                        '<select :value="modelValue" @change="$emit(\'update:modelValue\', $event.target.value)"><slot /></select>',
                },
                Checkbox: {
                    props: ['modelValue'],
                    emits: ['update:modelValue'],
                    template:
                        '<input type="checkbox" :checked="modelValue" @change="$emit(\'update:modelValue\', $event.target.checked)" />',
                },
            },
        },
    });
}

beforeEach(() => {
    sent.posts.length = 0;
    sent.forms.length = 0;
});

describe('the empty state', () => {
    it('says there are no stations and shows no table', () => {
        const wrapper = mountTab([]);

        expect(wrapper.find('[data-test="stations-empty"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('[data-test="stations-table"]').exists()).toBe(
            false,
        );
    });
});

describe('the printer column', () => {
    it('reads a station that never reported as unknown, with no report line', () => {
        const cell = mountTab([row()]).get('[data-test="station-printer"]');

        expect(cell.get('[data-test="station-printer-state"]').text()).toBe(
            'Unknown',
        );
        expect(cell.find('[data-test="station-report"]').exists()).toBe(false);
        expect(cell.find('[data-test="station-warning"]').exists()).toBe(false);
    });

    it('shows the state, the client version and when it reported', () => {
        const cell = mountTab([
            row({
                printerState: 'printing',
                clientVersion: '1.1.0',
                statusReportedAt: '2026-11-04T10:00:00+00:00',
                statusDetail: 'printer dymo now printing',
            }),
        ]).get('[data-test="station-printer"]');

        expect(cell.get('[data-test="station-printer-state"]').text()).toBe(
            'Printing',
        );
        expect(cell.get('[data-test="station-report"]').text()).toBe(
            'Client 1.1.0 · reported at 2026-11-04T10:00:00+00:00',
        );
        expect(cell.text()).toContain('printer dymo now printing');
    });

    it('warns about a stopped printer with open jobs', () => {
        const warning = mountTab([
            row({
                printerState: 'stopped',
                openJobs: 3,
                warning: 'printer_stopped',
            }),
        ]).get('[data-test="station-warning"]');

        expect(warning.attributes('role')).toBe('alert');
        expect(warning.text()).toContain('3 label(s) are waiting');
        expect(warning.text()).toContain('printer is stopped');
    });

    it('warns about a station that has not been seen', () => {
        const warning = mountTab([
            row({ openJobs: 1, warning: 'not_seen' }),
        ]).get('[data-test="station-warning"]');

        expect(warning.text()).toContain('has not been seen');
    });

    it('shows nothing for a revoked station', () => {
        const cell = mountTab([
            row({ status: 'revoked', warning: 'not_seen' }),
        ]).get('[data-test="station-printer"]');

        expect(cell.text()).toBe('—');
    });
});

describe('the row controls', () => {
    it('posts a new placement for the station', async () => {
        const wrapper = mountTab([row()]);

        await wrapper
            .get('[data-test="station-placement"]')
            .setValue('lane:l1');

        expect(sent.posts).toEqual([
            [
                '/admin/events/ev1/entrance/label-stations/st1/place',
                { checkpointId: null, laneId: 'l1' },
            ],
        ]);
    });

    it('posts print-on-check-in as a boolean', async () => {
        const wrapper = mountTab([row()]);

        await wrapper.get('[data-test="print-on-check-in"]').setValue(false);

        expect(sent.posts).toEqual([
            [
                '/admin/events/ev1/entrance/label-stations/st1/print-on-check-in',
                { enabled: false },
            ],
        ]);
    });

    it('offers placement and print-on-check-in for active stations only', () => {
        const wrapper = mountTab([row({ id: 'st2', status: 'expired' })]);

        expect(wrapper.find('[data-test="station-placement"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="print-on-check-in"]').exists()).toBe(
            false,
        );
    });

    it('names where a revoked station was placed', () => {
        const wrapper = mountTab([
            row({
                status: 'revoked',
                checkpointName: 'North gate',
                laneName: 'Lane 1',
            }),
        ]);

        expect(wrapper.get('[data-test="station-placement-cell"]').text()).toBe(
            'North gate → Lane 1',
        );
    });
});
