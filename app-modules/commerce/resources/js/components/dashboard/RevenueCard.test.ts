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
import RevenueCard from './RevenueCard.vue';

/**
 * Commerce's revenue card (step-5 §6, R71): one section per currency with
 * two lines, the totals, a per-brand table for several brands, and its own
 * empty wording.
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

function block(currency: string, brands: string[]) {
    return {
        currency,
        paid: [5, 15],
        refunded: [0, 2],
        totalPaid: '20.00',
        totalRefunded: '2.00',
        open: '9.00',
        breakdown: brands.map((name) => ({
            brandId: name,
            brandName: name,
            paid: '10.00',
            refunded: '1.00',
            open: '4.50',
        })),
    };
}

function payload(currencies: ReturnType<typeof block>[]) {
    return {
        timezone: 'Europe/Berlin',
        bucket: 'day',
        buckets: ['2026-10-16', '2026-10-17'],
        currencies,
    };
}

function mountCard() {
    return mount(RevenueCard, {
        props: {
            endpoint: '/admin/dashboard/commerce/revenue',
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

function respondWith(body: unknown) {
    fetchMock.mockResolvedValue({ ok: true, json: async () => body });
}

describe('RevenueCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('draws a section per currency with a paid and a refunded line', async () => {
        respondWith(payload([block('CHF', ['A']), block('EUR', ['A'])]));
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/commerce/revenue?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        const sections = wrapper.findAll('[data-test="revenue-currency"]');
        expect(sections).toHaveLength(2);

        for (const section of sections) {
            expect(section.find('path[stroke="var(--chart-1)"]').exists()).toBe(
                true,
            );
            expect(section.find('path[stroke="var(--chart-2)"]').exists()).toBe(
                true,
            );
        }

        expect(sections[0].find('[data-test="revenue-paid"]').text()).toMatch(
            /20[.,]00/,
        );
    });

    it('shows the per-brand table only for several brands', async () => {
        respondWith(payload([block('EUR', ['A'])]));
        const single = mountCard();
        await flushPromises();
        expect(single.find('[data-test="revenue-breakdown"]').exists()).toBe(
            false,
        );

        respondWith(payload([block('EUR', ['A', 'B'])]));
        const several = mountCard();
        await flushPromises();
        expect(several.find('[data-test="revenue-breakdown"]').exists()).toBe(
            true,
        );
    });

    it('says so when there is nothing to show', async () => {
        respondWith(payload([]));
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.text()).toContain('No payments in this period.');
        expect(wrapper.findAll('[data-test="revenue-currency"]')).toHaveLength(
            0,
        );
    });
});
