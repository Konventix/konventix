// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import CheckedInCard from './CheckedInCard.vue';

/**
 * Admission's checked-in card (#515): one progress row per running event,
 * the brand in the label only when several brands appear, and its own empty
 * wording.
 */
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
}));

const fetchMock = vi.fn();

function row(brand: string, event: string, checkedIn: number, tickets: number) {
    return {
        brandId: brand.toLowerCase(),
        brandName: brand,
        eventId: `${brand}-${event}`,
        eventName: event,
        checkedIn,
        guestTickets: tickets,
    };
}

function mountCard() {
    return mount(CheckedInCard, {
        props: {
            endpoint: '/admin/dashboard/admission/checked-in',
            period: 'period=30d',
            live: true,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('CheckedInCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint and draws a running event against its guest tickets', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [row('Brand A', 'Kon A', 2, 5)] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/admission/checked-in?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.findAll('[data-test="progress-item"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-test="progress-bar"]')).toHaveLength(1);
        expect(wrapper.text()).toContain('Kon A');
        expect(wrapper.text()).not.toContain('Brand A: Kon A');
    });

    it('names the brand when several brands run an event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [
                    row('Brand A', 'Kon A', 2, 5),
                    row('Brand B', 'Kon B', 0, 3),
                ],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('[data-test="progress-item"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Brand B: Kon B');
    });

    it('says so when no event is running', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No event is running.',
        );
    });
});
