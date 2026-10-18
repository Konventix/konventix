// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import TicketsCard from './TicketsCard.vue';

/**
 * Registration's tickets card (#514): one section per brand's next event,
 * one progress row per ticket type, no bar for an unlimited type, and its
 * own empty wording.
 */
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
}));

const fetchMock = vi.fn();

function mountCard() {
    return mount(TicketsCard, {
        props: {
            endpoint: '/admin/dashboard/registration/tickets',
            period: 'period=30d',
            live: true,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('TicketsCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint and draws each ticket type against its capacity', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [
                    {
                        brandId: 'a',
                        brandName: 'Brand A',
                        eventId: 'e1',
                        eventName: 'Kon A 2026',
                        running: true,
                        types: [
                            {
                                id: 't1',
                                name: 'Standard',
                                sold: 4,
                                capacity: 10,
                            },
                            { id: 't2', name: 'Crew', sold: 1, capacity: null },
                        ],
                    },
                ],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/registration/tickets?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.findAll('[data-test="tickets-event"]')).toHaveLength(1);
        expect(wrapper.text()).toContain('Kon A 2026');
        expect(wrapper.text()).not.toContain('Brand A');
        expect(wrapper.find('[data-test="tickets-running"]').exists()).toBe(
            true,
        );
        expect(wrapper.findAll('[data-test="progress-item"]')).toHaveLength(2);
        expect(wrapper.findAll('[data-test="progress-bar"]')).toHaveLength(1);
    });

    it('names the brand when several brands have a next event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [
                    {
                        brandId: 'a',
                        brandName: 'Brand A',
                        eventId: 'e1',
                        eventName: 'Kon A 2026',
                        running: false,
                        types: [],
                    },
                    {
                        brandId: 'b',
                        brandName: 'Brand B',
                        eventId: 'e2',
                        eventName: 'Kon B 2026',
                        running: false,
                        types: [],
                    },
                ],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('[data-test="tickets-event"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Brand B');
        expect(wrapper.text()).toContain('No registration types yet.');
        expect(wrapper.find('[data-test="tickets-running"]').exists()).toBe(
            false,
        );
    });

    it('says so when no brand has an upcoming event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="card-empty"]').text()).toBe(
            'No upcoming event.',
        );
    });
});
