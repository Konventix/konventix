// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

/**
 * The Event dashboard's money card (#92): hidden on a 403, an empty state,
 * the awaiting-settlement links per provider, and the cash desk link only
 * for an account that may book payments.
 */
vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
}));
vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: (key: string) => key,
}));

vi.mock('@/routes/admin/orders', () => ({
    index: (options?: { query?: Record<string, string> }) => ({
        url: `/admin/orders?${new URLSearchParams(options?.query).toString()}`,
    }),
}));
vi.mock('@/routes/admin/events/pickups', () => ({
    index: (args: { event: string }) => ({
        url: `/admin/events/${args.event}/pickups`,
    }),
}));
vi.mock('@/routes/admin/events/pos', () => ({
    index: (args: { event: string }) => ({
        url: `/admin/events/${args.event}/pos`,
    }),
}));

import EventRevenueCard from './EventRevenueCard.vue';

function respond(status: number, body: unknown = {}): void {
    vi.stubGlobal(
        'fetch',
        vi.fn().mockResolvedValue({
            ok: status === 200,
            status,
            json: async () => body,
        }),
    );
}

async function mountCard() {
    const wrapper = mount(EventRevenueCard, {
        props: { eventId: 'E1' },
        global: {
            mocks: {
                $t: (key: string, vars?: Record<string, string>) =>
                    key.replace(/:(\w+)/g, (_m, name) => vars?.[name] ?? ''),
            },
        },
    });
    await flushPromises();

    return wrapper;
}

const stats = {
    paid: [{ currency: 'EUR', gross: '190.50', count: 3, refunded: '0.00' }],
    open: [
        {
            provider: 'bank_transfer',
            providerLabel: 'Bank',
            currency: 'EUR',
            count: 2,
            gross: '42.00',
        },
    ],
    canBook: true,
};

afterEach(() => vi.unstubAllGlobals());

describe('EventRevenueCard', () => {
    it('renders nothing without the view-orders capability', async () => {
        respond(403);

        expect((await mountCard()).html()).toBe('<!--v-if-->');
    });

    it('shows an empty state without orders', async () => {
        respond(200, { paid: [], open: [], canBook: false });

        expect((await mountCard()).text()).toContain(
            'No orders for this event yet.',
        );
    });

    it('links to the filtered awaiting view and, with the booking capability, to the cash desk', async () => {
        respond(200, stats);
        const wrapper = await mountCard();

        const awaiting = wrapper.find('[data-test="open-payments-link"]');
        expect(awaiting.attributes('href')).toContain(
            'view=awaiting-settlement',
        );
        expect(awaiting.attributes('href')).toContain('provider=bank_transfer');
        expect(awaiting.attributes('href')).toContain('event=E1');
        expect(wrapper.find('[data-test="pos-link"]').attributes('href')).toBe(
            '/admin/events/E1/pos',
        );
        expect(wrapper.text()).toContain('Orders spanning several events');
    });

    it('shows reversed orders that wait for money again as their own card', async () => {
        respond(200, {
            ...stats,
            reversed: [{ currency: 'EUR', count: 1, gross: '15.00' }],
        });
        const wrapper = await mountCard();

        expect(wrapper.find('[data-test="reversed-card"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Open: payment reversed (EUR)');
    });

    it('links to the pickup console for an account that may hand over, once a pickup order is paid (F5d)', async () => {
        respond(200, { ...stats, canHandOver: true, pickupOrders: 4 });
        const link = (await mountCard()).find('[data-test="pickups-link"]');

        expect(link.attributes('href')).toBe('/admin/events/E1/pickups');
        expect(link.text()).toBe('Pickups (4)');
    });

    it('offers no pickup link without the capability or without a paid pickup order (F5d)', async () => {
        respond(200, { ...stats, canHandOver: false, pickupOrders: 4 });
        expect(
            (await mountCard()).find('[data-test="pickups-link"]').exists(),
        ).toBe(false);

        respond(200, { ...stats, canHandOver: true, pickupOrders: 0 });
        expect(
            (await mountCard()).find('[data-test="pickups-link"]').exists(),
        ).toBe(false);
    });

    it('hides the cash desk link without the booking capability', async () => {
        respond(200, { ...stats, canBook: false });

        expect(
            (await mountCard()).find('[data-test="pos-link"]').exists(),
        ).toBe(false);
    });
});
