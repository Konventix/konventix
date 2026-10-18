// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import {
    afterEach,
    beforeAll,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vitest';
import SalesCurveCard from './SalesCurveCard.vue';

/**
 * Registration's sales-curve card (#514): two lines (next, previous) with a
 * legend, the hint to pick one brand, and the empty state without an
 * upcoming event.
 */
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
}));

beforeAll(() => {
    globalThis.ResizeObserver = class {
        observe(): void {}
        unobserve(): void {}
        disconnect(): void {}
    } as unknown as typeof ResizeObserver;
});

const fetchMock = vi.fn();

function mountCard() {
    return mount(SalesCurveCard, {
        props: {
            endpoint: '/admin/dashboard/registration/sales-curve',
            period: 'period=30d',
            live: false,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('SalesCurveCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('draws the next event against the previous one', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                brandPicked: true,
                timezone: 'Europe/Berlin',
                days: [3, 2, 1, 0],
                next: {
                    eventId: 'n',
                    eventName: 'Kon 2026',
                    total: 4,
                    cumulative: [2, 4],
                },
                previous: {
                    eventId: 'p',
                    eventName: 'Kon 2025',
                    total: 7,
                    cumulative: [1, 3, 5, 7],
                },
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/registration/sales-curve?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.find('[data-test="sales-curve-total"]').text()).toBe(
            '4',
        );
        expect(wrapper.find('path[stroke="var(--chart-1)"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('path[stroke="var(--chart-2)"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('[data-test="legend-item"]')).toHaveLength(2);
    });

    it('asks for one brand when all brands are selected', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                brandPicked: false,
                timezone: 'UTC',
                days: [],
                next: null,
                previous: null,
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(
            wrapper.find('[data-test="sales-curve-pick-brand"]').exists(),
        ).toBe(true);
        expect(wrapper.find('svg[role="img"]').exists()).toBe(false);
    });

    it('says so when the brand has no upcoming event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                brandPicked: true,
                timezone: 'Europe/Berlin',
                days: [],
                next: null,
                previous: null,
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No upcoming event.',
        );
    });
});
