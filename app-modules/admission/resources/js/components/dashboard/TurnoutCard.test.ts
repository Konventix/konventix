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
import TurnoutCard from './TurnoutCard.vue';

/**
 * Admission's turnout card (#515): grouped bars per event (checked in, guest
 * tickets) with a legend, the brand in the label when several brands
 * appear, and its own empty wording.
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
    return mount(TurnoutCard, {
        props: {
            endpoint: '/admin/dashboard/admission/turnout',
            period: 'period=30d',
            live: false,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('TurnoutCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint and draws a pair of bars per event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [
                    {
                        brandId: 'b',
                        brandName: 'Brand B',
                        eventId: 'e1',
                        eventName: 'B Kon',
                        checkedIn: 1,
                        guestTickets: 2,
                    },
                    {
                        brandId: 'a',
                        brandName: 'Brand A',
                        eventId: 'e2',
                        eventName: 'Summer Kon',
                        checkedIn: 2,
                        guestTickets: 3,
                    },
                ],
                checkedIn: 3,
                guestTickets: 5,
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/admission/turnout?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.find('[data-test="turnout-total"]').text()).toBe(
            '3 / 5',
        );
        expect(wrapper.findAll('rect[data-test="bar"]')).toHaveLength(4);
        expect(wrapper.findAll('[data-test="legend-item"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Brand A: Summer Kon');
    });

    it('says so when no event ended in the period', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [], checkedIn: 0, guestTickets: 0 }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No event ended in this period.',
        );
        expect(wrapper.find('svg[role="img"]').exists()).toBe(false);
    });
});
