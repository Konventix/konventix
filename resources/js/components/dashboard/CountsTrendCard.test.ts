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
import CountsTrendCard from './CountsTrendCard.vue';

/**
 * The shared count-trend card (step-5 Task 5): the total, a line for one
 * brand, stacked bars for several, the breakdown table with its extra
 * figure, and the card's own empty wording.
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
    extra: Record<string, number> = {},
) {
    return {
        timezone: 'UTC',
        bucket: 'day',
        buckets: ['2026-10-16', '2026-10-17'],
        total: series.reduce(
            (sum, entry) => sum + entry.values.reduce((a, b) => a + b, 0),
            0,
        ),
        series,
        breakdown: series.map((entry) => ({
            brandId: entry.brandId,
            brandName: entry.brandName,
            count: entry.values.reduce((a, b) => a + b, 0),
            extra: extra[entry.brandId] ?? null,
        })),
    };
}

function mountCard(extra: Record<string, unknown> = {}) {
    return mount(CountsTrendCard, {
        props: {
            endpoint: '/admin/dashboard/x/y',
            period: 'period=30d',
            title: 'New members',
            valueLabel: 'New members',
            emptyText: 'Nobody new in this period.',
            ...extra,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('CountsTrendCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('draws one brand as a line and shows the extra figure in the table', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () =>
                payload(
                    [{ brandId: 'a', brandName: 'Brand A', values: [2, 3] }],
                    {
                        a: 40,
                    },
                ),
        });
        const wrapper = mountCard({ extraLabel: 'Members' });
        await flushPromises();

        expect(wrapper.find('[data-test="counts-total"]').text()).toBe('5');
        expect(wrapper.find('path[stroke="var(--chart-1)"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('[data-test="counts-row"]')).toHaveLength(1);
        expect(wrapper.text()).toContain('40');
    });

    it('stacks several brands as bars with one table row each', async () => {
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
        expect(wrapper.findAll('[data-test="counts-row"]')).toHaveLength(2);
    });

    it("says the card's own empty text when nothing happened", async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () =>
                payload([
                    { brandId: 'a', brandName: 'Brand A', values: [0, 0] },
                ]),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.text()).toContain('Nobody new in this period.');
    });
});
