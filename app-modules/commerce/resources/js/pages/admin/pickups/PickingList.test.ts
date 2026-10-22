// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

/**
 * The picking list page (F5d): one row per variant with the four quantities,
 * the deposit column only when some variant carries one, and the CSV button
 * only when there is something to download.
 */
const { interpolate } = vi.hoisted(() => ({
    interpolate: (
        key: string,
        replacements: Record<string, string> = {},
    ): string =>
        Object.entries(replacements).reduce(
            (text, [name, value]) => text.replace(`:${name}`, value),
            key,
        ),
}));

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => 'en',
    trans: interpolate,
}));
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ render: () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots, attrs }) =>
            () =>
                h('a', { href: props.href, ...attrs }, slots.default?.()),
    }),
}));
vi.mock('@/routes/admin/events/pickups', () => ({
    index: (event: string) => ({ url: `/events/${event}/pickups` }),
}));
vi.mock('@/routes/admin/events/pickups/picking-list', () => ({
    csv: (event: string) => ({
        url: `/events/${event}/pickups/picking-list.csv`,
    }),
}));

import PickingList from './PickingList.vue';

type Row = Konventix.Commerce.Data.PickingListRowData;

function row(overrides: Partial<Row> = {}): Row {
    return {
        variantId: 'v1',
        label: 'Club Mate 0,33 l',
        sku: 'CM-033',
        total: 17,
        prepared: 12,
        open: 5,
        handedOver: 5,
        depositGross: '2.38',
        currency: 'EUR',
        ...overrides,
    };
}

const mountPage = (rows: Row[], orderCount = 5) =>
    mount(PickingList, {
        props: {
            eventId: 'e1',
            pickupPoint: { eventId: 'e1', state: 'one', names: ['Infopoint'] },
            orderCount,
            rows,
        } as never,
        global: { mocks: { $t: interpolate } },
    });

describe('picking list page', () => {
    it('shows the quantities per variant and the way to the CSV', () => {
        const wrapper = mountPage([
            row(),
            row({
                variantId: 'v2',
                label: 'Radler',
                sku: null,
                depositGross: null,
            }),
        ]);
        const text = wrapper.text();

        expect(text).toContain('Club Mate 0,33 l');
        expect(text).toContain('Radler');
        expect(text).toContain('Total');
        expect(text).toContain('Still to prepare');
        expect(text).toContain('Deposit (gross)');
        expect(text).toContain('5 paid orders to collect at Infopoint');
        expect(
            wrapper.get('[data-test="picking-list-csv"]').attributes('href'),
        ).toBe('/events/e1/pickups/picking-list.csv');
        expect(
            wrapper.get('[data-test="back-to-pickups"]').attributes('href'),
        ).toBe('/events/e1/pickups');
    });

    it('leaves the deposit column out when no variant has a deposit', () => {
        const wrapper = mountPage([row({ depositGross: null })]);

        expect(wrapper.text()).not.toContain('Deposit (gross)');
    });

    it('offers no download for an empty list and says why', () => {
        const wrapper = mountPage([], 0);

        expect(wrapper.find('[data-test="picking-list-csv"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain(
            'Nobody has paid for goods to collect',
        );
    });
});
