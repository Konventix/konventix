// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

/**
 * The pickup code of a paid pickup order on the payer's order page (F5c,
 * D-COM-22): the typed code beside its QR, where each line stands, the
 * photo-ID line while something restricted is left, and nothing to show once
 * everything is collected.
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

vi.mock('laravel-vue-i18n', () => ({ trans: interpolate }));

import PickupCodeCard from './PickupCodeCard.vue';

type Pickup = Konventix.Commerce.Data.MyPickupData;
type Line = Konventix.Commerce.Data.PickupLineData;

function line(overrides: Partial<Line> = {}): Line {
    return {
        orderLineId: 'l1',
        label: 'Club Mate',
        quantity: 6,
        handedOverQuantity: 0,
        creditedQuantity: 0,
        leftQuantity: 6,
        status: 'paid',
        minimumAge: null,
        preparedAt: null,
        handedOverAt: null,
        ...overrides,
    };
}

function pickup(overrides: Partial<Pickup> = {}): Pickup {
    return {
        code: 'K7QM-4XWD',
        qrSvg: '<svg data-test="qr-svg"></svg>',
        lines: [line()],
        open: true,
        minimumAge: null,
        ...overrides,
    };
}

const mountCard = (value: Pickup) =>
    mount(PickupCodeCard, {
        props: { pickup: value },
        global: { mocks: { $t: interpolate } },
    });

describe('PickupCodeCard', () => {
    it('prints the code as text and the QR as an image with a name', () => {
        const wrapper = mountCard(pickup());

        expect(wrapper.get('[data-test="pickup-code"]').text()).toBe(
            'K7QM-4XWD',
        );
        const qr = wrapper.get('[data-test="pickup-qr"]');
        expect(qr.attributes('role')).toBe('img');
        expect(qr.attributes('aria-label')).toBe('QR code of your pickup code');
        expect(qr.find('[data-test="qr-svg"]').exists()).toBe(true);
        expect(wrapper.text()).toContain(
            'Whoever shows the code gets the goods',
        );
    });

    it('says where each line stands', () => {
        const wrapper = mountCard(
            pickup({
                lines: [
                    line({ orderLineId: 'a', status: 'paid' }),
                    line({
                        orderLineId: 'b',
                        label: 'Wasser',
                        status: 'prepared',
                        handedOverQuantity: 2,
                        leftQuantity: 4,
                    }),
                    line({
                        orderLineId: 'c',
                        label: 'Chips',
                        status: 'handed_over',
                        handedOverQuantity: 6,
                        leftQuantity: 0,
                    }),
                ],
            }),
        );

        const rows = wrapper.findAll('[data-test="pickup-lines"] li');

        expect(rows).toHaveLength(3);
        expect(rows[0].text()).toContain('6× Club Mate');
        expect(rows[0].text()).toContain('Paid');
        expect(rows[1].text()).toContain('2 of 6 handed over');
        expect(rows[2].text()).toContain('Handed over');
    });

    it('counts a partial handover against what a refund left', () => {
        const wrapper = mountCard(
            pickup({
                lines: [
                    line({
                        status: 'prepared',
                        handedOverQuantity: 1,
                        creditedQuantity: 2,
                        leftQuantity: 3,
                    }),
                ],
            }),
        );

        expect(wrapper.get('[data-test="pickup-lines"]').text()).toContain(
            '1 of 4 handed over',
        );
    });

    it('asks for photo ID while something restricted is left', () => {
        const wrapper = mountCard(pickup({ minimumAge: 18 }));

        expect(wrapper.get('[data-test="pickup-age-note"]').text()).toContain(
            'aged 18 or over',
        );
    });

    it('drops the ID line and says all is handed over once nothing is left', () => {
        const wrapper = mountCard(
            pickup({
                open: false,
                minimumAge: 18,
                lines: [line({ status: 'handed_over', leftQuantity: 0 })],
            }),
        );

        expect(wrapper.find('[data-test="pickup-age-note"]').exists()).toBe(
            false,
        );
        expect(wrapper.get('[data-test="pickup-complete"]').text()).toContain(
            'Everything in this order has been handed over.',
        );
    });
});
