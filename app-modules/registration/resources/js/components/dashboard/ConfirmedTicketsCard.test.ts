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
import ConfirmedTicketsCard from './ConfirmedTicketsCard.vue';

/**
 * Registration's confirmed-tickets card (#514): the total, a line for one
 * brand, stacked bars for several, and its own empty wording.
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

function payload(
    series: { brandId: string; brandName: string; values: number[] }[],
) {
    const sum = (values: number[]) => values.reduce((a, b) => a + b, 0);

    return {
        timezone: 'Europe/Berlin',
        bucket: 'day',
        buckets: ['2026-10-16', '2026-10-17'],
        total: series.reduce((total, entry) => total + sum(entry.values), 0),
        series,
        breakdown: series.map((entry) => ({
            brandId: entry.brandId,
            brandName: entry.brandName,
            confirmed: sum(entry.values),
        })),
    };
}

function mountCard() {
    return mount(ConfirmedTicketsCard, {
        props: {
            endpoint: '/admin/dashboard/registration/confirmed',
            period: 'period=30d',
            live: false,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('ConfirmedTicketsCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint with the period and draws one brand as a line', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () =>
                payload([
                    { brandId: 'a', brandName: 'Brand A', values: [2, 3] },
                ]),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/registration/confirmed?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.find('[data-test="confirmed-total"]').text()).toBe('5');
        expect(wrapper.find('path[stroke="var(--chart-1)"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('rect[data-test="bar"]')).toHaveLength(0);
    });

    it('stacks several brands as bars', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () =>
                payload([
                    { brandId: 'a', brandName: 'Brand A', values: [2, 3] },
                    { brandId: 'b', brandName: 'Brand B', values: [1, 0] },
                ]),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('rect[data-test="bar"]')).toHaveLength(3);
        expect(wrapper.findAll('[data-test="legend-item"]')).toHaveLength(2);
    });

    it('says so when nothing was confirmed', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () =>
                payload([
                    { brandId: 'a', brandName: 'Brand A', values: [0, 0] },
                ]),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No ticket confirmed in this period.',
        );
        expect(wrapper.find('svg[role="img"]').exists()).toBe(false);
    });
});
