// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

/**
 * The pickup point's console page (F5d): the search and the status filter ask
 * the server (nothing is filtered here), a row is a link that opens its
 * order, a new search drops the open order so its own match can open, and the
 * list asks again every 15 s while the tab is visible and nothing is being sent.
 */
const { interpolate, get, reload } = vi.hoisted(() => ({
    interpolate: (
        key: string,
        replacements: Record<string, string> = {},
    ): string =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
    get: vi.fn(),
    reload: vi.fn(),
}));

vi.mock('laravel-vue-i18n', () => ({ trans: interpolate }));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots, attrs }) =>
            () =>
                h('a', { href: props.href, ...attrs }, slots.default?.()),
    }),
    router: { get, reload },
}));
vi.mock('@/routes/admin/events/pickups', () => ({
    index: (
        event: string,
        options?: { query?: Record<string, string | number> },
    ) => ({
        url: `/events/${event}/pickups${options?.query ? `?${new URLSearchParams(Object.entries(options.query).map(([k, v]) => [k, String(v)])).toString()}` : ''}`,
    }),
    pickingList: (event: string) => ({
        url: `/events/${event}/pickups/picking-list`,
    }),
}));
vi.mock('@/lib/datetime', () => ({
    formatDateTime: (value: string | null) => `at ${value}`,
}));
vi.mock('../../../components/admin/PickupOrderPanel.vue', () => ({
    default: defineComponent({
        props: ['eventId', 'order', 'busy'],
        emits: ['update:busy', 'next'],
        setup:
            (props, { emit }) =>
            () =>
                h('div', { 'data-test': 'panel' }, [
                    h('button', {
                        'data-test': 'panel-busy',
                        onClick: () => emit('update:busy', true),
                    }),
                    h('button', {
                        'data-test': 'panel-idle',
                        onClick: () => emit('update:busy', false),
                    }),
                    h('button', {
                        'data-test': 'panel-next',
                        onClick: () => emit('next'),
                    }),
                    props.order.orderId,
                ]),
    }),
}));

import Index from './Index.vue';

type Order = Konventix.Commerce.Data.PickupOrderData;

function order(id: string, overrides: Partial<Order> = {}): Order {
    return {
        orderId: id,
        orderReference: id.toUpperCase(),
        pickupCode: 'K7QM-4XWD',
        fulfillmentType: 'pickup_at_event',
        eventId: 'e1',
        paidAt: '2026-10-21T10:00:00+00:00',
        buyerName: `Buyer ${id}`,
        buyerUsername: null,
        ticketCheckedIn: true,
        lines: [
            {
                orderLineId: `${id}-l`,
                label: 'Club Mate',
                quantity: 6,
                handedOverQuantity: 0,
                creditedQuantity: 0,
                leftQuantity: 6,
                status: 'paid',
                minimumAge: null,
                preparedAt: null,
                handedOverAt: null,
            },
        ],
        open: true,
        progress: 'paid',
        minimumAge: null,
        ...overrides,
    };
}

function mountPage(overrides: Record<string, unknown> = {}) {
    return mount(Index, {
        props: {
            eventId: 'e1',
            pickupPoint: { eventId: 'e1', state: 'one', names: ['Infopoint'] },
            orders: [order('o1'), order('o2')],
            selected: null,
            counts: {
                all: 4,
                open: 3,
                paid: 2,
                prepared: 1,
                partial: 0,
                done: 1,
            },
            truncated: false,
            status: 'open',
            search: null,
            limit: 50,
            ...overrides,
        } as never,
        global: { mocks: { $t: interpolate } },
    });
}

describe('pickup console page', () => {
    beforeEach(() => {
        get.mockReset();
        reload.mockReset();
        vi.useFakeTimers();
    });

    afterEach(() => vi.useRealTimers());

    it('lists the orders as links that open their order, keeping the filter and the search', () => {
        const wrapper = mountPage({
            status: 'prepared',
            search: 'peter',
            limit: 100,
        });
        const link = wrapper.get('[data-test="order-o2"]');

        expect(link.attributes('href')).toBe(
            '/events/e1/pickups?status=prepared&search=peter&order=o2&limit=100',
        );
        expect(wrapper.text()).toContain('Buyer o1');
        expect(wrapper.text()).toContain('K7QM-4XWD');
    });

    it('marks the open order in the list and shows its panel', () => {
        const wrapper = mountPage({ selected: order('o2') });

        expect(
            wrapper.get('[data-test="order-o2"]').attributes('aria-current'),
        ).toBe('true');
        expect(
            wrapper.get('[data-test="order-o1"]').attributes('aria-current'),
        ).toBeUndefined();
        expect(wrapper.get('[data-test="panel"]').text()).toContain('o2');
        expect(wrapper.find('[data-test="no-selection"]').exists()).toBe(false);
    });

    it('asks the server for a search after a pause, without the order that was open', async () => {
        const wrapper = mountPage({ selected: order('o1') });

        await wrapper.get('[data-test="pickup-search"]').setValue('K7QM');
        expect(get).not.toHaveBeenCalled();

        vi.advanceTimersByTime(300);

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]![0]).toBe('/events/e1/pickups');
        expect(get.mock.calls[0]![1]).toEqual({ search: 'K7QM' });
    });

    it('searches at once on Enter, the way a scanner keyboard ends a code', async () => {
        const wrapper = mountPage();

        await wrapper
            .get('[data-test="pickup-search"]')
            .setValue('  k7qm4xwd ');
        await wrapper.get('form[role="search"]').trigger('submit');

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0]![1]).toEqual({ search: 'k7qm4xwd' });
    });

    it('filters by step, keeping the search and the open order, and says which is on', async () => {
        const wrapper = mountPage({ selected: order('o1'), search: 'peter' });

        expect(
            wrapper.get('[data-test="filter-open"]').attributes('aria-pressed'),
        ).toBe('true');
        expect(wrapper.get('[data-test="filter-paid"]').text()).toContain(
            '(2)',
        );

        await wrapper.get('[data-test="filter-paid"]').trigger('click');

        expect(get.mock.calls[0]![1]).toEqual({
            status: 'paid',
            search: 'peter',
            order: 'o1',
        });
    });

    it('shows more when the list was cut', async () => {
        const wrapper = mountPage({ truncated: true });

        await wrapper.get('[data-test="show-more"]').trigger('click');

        expect(get.mock.calls[0]![1]).toEqual({ limit: 100 });
    });

    it('says what an empty list means', () => {
        expect(
            mountPage({
                orders: [],
                counts: {
                    all: 0,
                    open: 0,
                    paid: 0,
                    prepared: 0,
                    partial: 0,
                    done: 0,
                },
            })
                .get('[data-test="pickup-empty"]')
                .text(),
        ).toContain('Nobody has paid');
        expect(
            mountPage({ orders: [], search: 'x' })
                .get('[data-test="pickup-empty"]')
                .text(),
        ).toContain('No order matches your search.');
    });

    it('warns when the event has no pickup point or several', () => {
        expect(
            mountPage().find('[data-test="pickup-point-warning"]').exists(),
        ).toBe(false);
        expect(
            mountPage({
                pickupPoint: { eventId: 'e1', state: 'none', names: [] },
            })
                .get('[data-test="pickup-point-warning"]')
                .text(),
        ).toContain('no pickup point');
        expect(
            mountPage({
                pickupPoint: {
                    eventId: 'e1',
                    state: 'several',
                    names: ['A', 'B'],
                },
            })
                .get('[data-test="pickup-point-warning"]')
                .text(),
        ).toContain('more than one pickup point');
    });

    it('asks again every 15 seconds, and not while a request of the panel is on its way', async () => {
        const wrapper = mountPage({ selected: order('o1') });

        vi.advanceTimersByTime(15000);
        expect(reload).toHaveBeenCalledTimes(1);
        expect(reload.mock.calls[0]![0].only).toContain('orders');
        expect(reload.mock.calls[0]![0].only).toContain('selected');

        await wrapper.get('[data-test="panel-busy"]').trigger('click');
        await flushPromises();
        vi.advanceTimersByTime(45000);
        expect(reload).toHaveBeenCalledTimes(1);

        await wrapper.get('[data-test="panel-idle"]').trigger('click');
        await flushPromises();
        vi.advanceTimersByTime(15000);
        expect(reload).toHaveBeenCalledTimes(2);
    });

    it('brings the panel into view below the two-column layout when another order opens', async () => {
        const scrollIntoView = vi.fn();
        Element.prototype.scrollIntoView = scrollIntoView;
        vi.stubGlobal('matchMedia', (query: string) => ({
            matches: query.includes('min-width: 1024px') ? narrow.wide : false,
        }));

        const narrow = { wide: false };
        const wrapper = mountPage({ selected: order('o1') });

        await wrapper.setProps({ selected: order('o2') });
        await flushPromises();
        expect(scrollIntoView).toHaveBeenCalledTimes(1);

        // The same order refreshed by the poll does not move the page.
        await wrapper.setProps({ selected: order('o2') });
        await flushPromises();
        expect(scrollIntoView).toHaveBeenCalledTimes(1);

        // Beside the list there is nothing to scroll to.
        narrow.wide = true;
        await wrapper.setProps({ selected: order('o1') });
        await flushPromises();
        expect(scrollIntoView).toHaveBeenCalledTimes(1);

        vi.unstubAllGlobals();
    });

    it('goes back to an empty search for the next order', async () => {
        const wrapper = mountPage({
            selected: order('o1'),
            search: 'peter',
            status: 'paid',
        });

        await wrapper.get('[data-test="panel-next"]').trigger('click');

        expect(get.mock.calls[0]![1]).toEqual({ status: 'paid' });
        expect(
            (
                wrapper.get('[data-test="pickup-search"]')
                    .element as HTMLInputElement
            ).value,
        ).toBe('');

        // The emptied box is not a second search.
        await flushPromises();
        vi.advanceTimersByTime(1000);
        expect(get).toHaveBeenCalledTimes(1);
    });
});
