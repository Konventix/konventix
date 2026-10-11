// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

/**
 * The status an order awaiting a transfer or a door payment shows (#373):
 * one component for the two pay pages and the order page.
 */
vi.mock('@inertiajs/vue3', () => ({
    Link: {
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    },
}));
vi.mock('@/lib/datetime', () => ({
    formatCalendarDate: (value: string) => `day ${value}`,
}));

import AwaitingSettlementNotice from './AwaitingSettlementNotice.vue';

const mountNotice = (props: Record<string, unknown>) =>
    mount(AwaitingSettlementNotice, {
        props: props as never,
        global: { mocks: { $t: (key: string) => key } },
    });

describe('AwaitingSettlementNotice', () => {
    it('renders nothing for a hosted payment', () => {
        const wrapper = mountNotice({ via: null, variant: 'summary' });

        expect(wrapper.find('[role="status"]').exists()).toBe(false);
    });

    it('summarises a transfer with its due day and the order page link', () => {
        const wrapper = mountNotice({
            via: 'bank_transfer',
            variant: 'summary',
            dueOn: '2026-11-03',
            orderUrl: '/my/orders/o1',
        });

        expect(wrapper.text()).toContain('Bank transfer (prepayment)');
        expect(wrapper.text()).toContain('Pay by');
        expect(wrapper.find('time').attributes('datetime')).toBe('2026-11-03');
        expect(wrapper.find('time').text()).toBe('day 2026-11-03');
        expect(wrapper.find('a').attributes('href')).toBe('/my/orders/o1');
    });

    it('omits the due day when there is none', () => {
        const wrapper = mountNotice({
            via: 'bank_transfer',
            variant: 'summary',
            orderUrl: '/my/orders/o1',
        });

        expect(wrapper.find('time').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Pay by');
    });

    it('summarises a door payment without a due day', () => {
        const wrapper = mountNotice({
            via: 'on_site',
            variant: 'summary',
            dueOn: '2026-11-03',
            orderUrl: '/my/orders/o1',
        });

        expect(wrapper.text()).toContain('Pay at the entrance');
        expect(wrapper.find('time').exists()).toBe(false);
    });

    it('words the waiting transfer banner', () => {
        const wrapper = mountNotice({
            via: 'bank_transfer',
            variant: 'banner',
        });

        expect(wrapper.text()).toContain('Waiting for your bank transfer.');
        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.classes()).toContain('text-text-muted');
        expect(wrapper.classes()).not.toContain('text-sm');
    });

    it('words the overdue transfer banner as a warning', () => {
        const wrapper = mountNotice({
            via: 'bank_transfer',
            variant: 'banner',
            overdue: true,
        });

        expect(wrapper.text()).toContain('The payment deadline has passed');
        expect(wrapper.classes()).toContain('text-warning');
    });

    it('words the door payment banner, overdue or not', () => {
        const wrapper = mountNotice({
            via: 'on_site',
            variant: 'banner',
            overdue: true,
        });

        expect(wrapper.text()).toContain('You pay at the entrance.');
        expect(wrapper.text()).not.toContain('payment deadline');
    });

    it('lets long text wrap instead of widening a 360 px screen', () => {
        const wrapper = mountNotice({
            via: 'bank_transfer',
            variant: 'summary',
            dueOn: '2026-11-03',
        });

        expect(wrapper.classes()).toEqual(
            expect.arrayContaining(['min-w-0', 'break-words']),
        );
        expect(wrapper.find('span > span').classes()).toContain('min-w-0');
    });
});
