// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import SeatsCard from './SeatsCard.vue';

/**
 * Resources' seats card (#524): one section per brand's next event with the
 * booked / held / free bar, the blocked places named under it, the seats
 * still without a place as a link, and its own empty wording.
 */
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

const fetchMock = vi.fn();

function translate(key: string, replace: Record<string, string> = {}) {
    return Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}

function mountCard() {
    return mount(SeatsCard, {
        props: {
            endpoint: '/admin/dashboard/resources/seats',
            period: 'period=30d',
            live: true,
        },
        global: { mocks: { $t: translate } },
    });
}

function seatsEvent(overrides: Record<string, unknown> = {}) {
    return {
        brandId: 'a',
        brandName: 'Brand A',
        eventId: 'e1',
        eventName: 'Kon A 2026',
        running: false,
        places: 8,
        booked: 3,
        held: 1,
        blocked: 1,
        free: 3,
        unplaced: 4,
        unplacedUrl: '/admin/events/e1/seating/unplaced',
        ...overrides,
    };
}

describe('SeatsCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint and draws booked, held and free with the blocked and unplaced figures', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [seatsEvent()] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/resources/seats?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.findAll('[data-test="seats-event"]')).toHaveLength(1);
        expect(wrapper.text()).toContain('Kon A 2026');
        expect(wrapper.text()).not.toContain('Brand A');
        expect(wrapper.find('[role="img"]').attributes('aria-label')).toBe(
            'Seats: Kon A 2026: Booked 3, Held 1, Free 3',
        );
        expect(wrapper.find('[data-test="seats-blocked"]').text()).toBe(
            '1 seats blocked',
        );
        const unplaced = wrapper.find('[data-test="seats-unplaced"]');
        expect(unplaced.text()).toBe('Still without a place: 4');
        expect(unplaced.attributes('href')).toBe(
            '/admin/events/e1/seating/unplaced',
        );
        expect(wrapper.find('[data-test="seats-running"]').exists()).toBe(
            false,
        );
    });

    it('leaves out the blocked caption and the unplaced link when there is nothing to say', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [seatsEvent({ blocked: 0, unplaced: 0 })],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="seats-blocked"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="seats-unplaced"]').exists()).toBe(
            false,
        );
    });

    it('names the brand when several brands have a next event, and marks a running one', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [
                    seatsEvent(),
                    seatsEvent({
                        brandId: 'b',
                        brandName: 'Brand B',
                        eventId: 'e2',
                        eventName: 'Kon B 2026',
                        running: true,
                    }),
                ],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('[data-test="seats-event"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Brand B');
        expect(wrapper.findAll('[data-test="seats-running"]')).toHaveLength(1);
    });

    it('says so when no next event has a published plan', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No seat plan published for the next event.',
        );
    });
});
