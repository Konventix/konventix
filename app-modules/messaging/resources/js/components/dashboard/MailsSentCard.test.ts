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
import MailsSentCard from './MailsSentCard.vue';

/**
 * Messaging's dashboard card (#504): the total, a line for one brand and
 * stacked bars for several, the budgets, and its own empty wording.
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

const budget = {
    key: 'default',
    label: 'Shared budget',
    shared: true,
    brandNames: ['Brand A', 'Brand B'],
    hourUsed: 3,
    hourLimit: 100,
    dayUsed: 40,
    dayLimit: 500,
    timezone: 'UTC',
};

function payload(
    series: { brandId: string; brandName: string; values: number[] }[],
) {
    const total = series.reduce(
        (sum, entry) => sum + entry.values.reduce((a, b) => a + b, 0),
        0,
    );

    return {
        timezone: 'Europe/Berlin',
        bucket: 'day',
        buckets: ['2026-10-16', '2026-10-17'],
        total,
        series,
        breakdown: series.map((entry) => ({
            brandId: entry.brandId,
            brandName: entry.brandName,
            sent: entry.values.reduce((a, b) => a + b, 0),
        })),
        budgets: [budget],
    };
}

function mountCard() {
    return mount(MailsSentCard, {
        props: {
            endpoint: '/admin/dashboard/messaging/mails-sent',
            period: 'period=30d',
            live: false,
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('MailsSentCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint with the period and draws one brand as a line, with its budget', async () => {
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
            '/admin/dashboard/messaging/mails-sent?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.find('[data-test="mails-sent-total"]').text()).toBe('5');
        expect(wrapper.find('path[stroke="var(--chart-1)"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('rect[data-test="bar"]')).toHaveLength(0);
        expect(wrapper.findAll('[data-test="mail-budget"]')).toHaveLength(1);
        expect(wrapper.text()).toContain('Used by Brand A, Brand B');
        expect(wrapper.findAll('[data-test="progress-item"]')).toHaveLength(2);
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

    it('says so when nothing was sent, and still shows the budgets', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () =>
                payload([
                    { brandId: 'a', brandName: 'Brand A', values: [0, 0] },
                ]),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.text()).toContain('No mail sent in this period.');
        expect(wrapper.find('svg[role="img"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-test="mail-budget"]')).toHaveLength(1);
    });
});
