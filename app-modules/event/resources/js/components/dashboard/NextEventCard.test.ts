// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import NextEventCard from './NextEventCard.vue';

/**
 * Event's next-event card (#525): one section per brand's next event with
 * its name (a link), start and end in the brand's zone, and either the days
 * to start, "Starts today", or "Running".
 */
vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { admin: { selection: { brandId: null, running: [] } } },
    }),
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

// The formatter is the shell's; here it only has to be handed the brand's zone.
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (
        value: string,
        options: { timeZone?: string } = {},
    ): string => `${value} @ ${options.timeZone}`,
}));

const fetchMock = vi.fn();

function translate(key: string, replace: Record<string, string> = {}) {
    return Object.entries(replace).reduce(
        (text, [name, value]) => text.replace(`:${name}`, value),
        key,
    );
}

function mountCard() {
    return mount(NextEventCard, {
        props: {
            endpoint: '/admin/dashboard/event/next',
            period: 'period=30d',
            live: true,
        },
        global: { mocks: { $t: translate } },
    });
}

function nextEvent(overrides: Record<string, unknown> = {}) {
    return {
        brandId: 'a',
        brandName: 'Brand A',
        eventId: 'e1',
        eventName: 'Kon A 2026',
        running: false,
        startsAt: '2026-10-24T08:00:00+02:00',
        endsAt: '2026-10-25T16:00:00+01:00',
        timezone: 'Europe/Berlin',
        daysToStart: 7,
        url: '/admin/events/e1',
        ...overrides,
    };
}

describe('NextEventCard', () => {
    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('asks its endpoint and shows the name as a link, both dates in the brand zone and the days to start', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [nextEvent()] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith(
            '/admin/dashboard/event/next?period=30d',
            expect.objectContaining({
                headers: { Accept: 'application/json' },
            }),
        );
        expect(wrapper.findAll('[data-test="next-event"]')).toHaveLength(1);
        const link = wrapper.find('[data-test="next-event-link"]');
        expect(link.text()).toBe('Kon A 2026');
        expect(link.attributes('href')).toBe('/admin/events/e1');
        expect(wrapper.find('[data-test="next-event-starts"]').text()).toBe(
            '2026-10-24T08:00:00+02:00 @ Europe/Berlin',
        );
        expect(wrapper.find('[data-test="next-event-ends"]').text()).toBe(
            '2026-10-25T16:00:00+01:00 @ Europe/Berlin',
        );
        expect(wrapper.find('[data-test="next-event-days"]').text()).toContain(
            '7',
        );
        expect(wrapper.text()).toContain('Days to start');
        expect(wrapper.text()).not.toContain('Brand A');
        expect(wrapper.find('[data-test="next-event-running"]').exists()).toBe(
            false,
        );
    });

    it('says "Starts today" on the start day', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({ events: [nextEvent({ daysToStart: 0 })] }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="next-event-days"]').text()).toBe(
            'Starts today',
        );
    });

    it('says "Running" instead of counting days for a running event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [nextEvent({ running: true, daysToStart: null })],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.find('[data-test="next-event-running"]').text()).toBe(
            'Running',
        );
        expect(wrapper.find('[data-test="next-event-days"]').exists()).toBe(
            false,
        );
    });

    it('names the brand when several brands have a next event', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            json: async () => ({
                events: [
                    nextEvent(),
                    nextEvent({
                        brandId: 'b',
                        brandName: 'Brand B',
                        eventId: 'e2',
                        eventName: 'Kon B 2026',
                        url: '/admin/events/e2',
                    }),
                ],
            }),
        });
        const wrapper = mountCard();
        await flushPromises();

        expect(wrapper.findAll('[data-test="next-event"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('Brand A');
        expect(wrapper.text()).toContain('Brand B');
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
