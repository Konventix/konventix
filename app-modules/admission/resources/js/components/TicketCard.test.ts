// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { glitterMask, overprintMask } from './holoSticker';
import TicketCard from './TicketCard.vue';
import TicketHolderBand from './TicketHolderBand.vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { brand: { name: 'SXLAN' } } }),
}));

/**
 * #824: the foil is one decorative layer on the card, absent on a dead
 * ticket and never an accessibility node; the scan code's box sits above it;
 * the collector number is printed under the door code.
 */
describe('TicketCard', () => {
    it('draws a hidden, inert holographic layer and keeps the bands', () => {
        const wrapper = mount(TicketCard, {
            slots: { default: '<p data-test="band">band</p>' },
            attrs: { 'aria-label': 'Ticket' },
        });

        const layer = wrapper.find('.ticket-holo');

        expect(layer.exists()).toBe(true);
        expect(layer.attributes('aria-hidden')).toBe('true');
        expect(layer.text()).toBe('');
        expect(wrapper.find('[data-test="band"]').exists()).toBe(true);
        expect(wrapper.element.tagName).toBe('ARTICLE');
        expect(wrapper.attributes('aria-label')).toBe('Ticket');
    });

    it('overprints the foil with the event mark and the brand name, like a holo sticker', () => {
        const wrapper = mount(TicketCard, { props: { eventMark: 'sx32' } });
        const print = decodeURIComponent(
            (wrapper.element as HTMLElement).style.getPropertyValue(
                '--holo-print',
            ),
        );

        expect(wrapper.find('.holo-print').exists()).toBe(true);
        expect(wrapper.find('.holo-glitter-pool').exists()).toBe(true);
        expect(print).toContain('>SX32</text>');
        expect(print).toContain('>SXLAN</text>');
    });

    it('scatters the same glitter on every render', () => {
        const tile = decodeURIComponent(glitterMask());

        expect(glitterMask()).toBe(glitterMask());
        expect(glitterMask(7)).not.toBe(glitterMask());
        expect(tile.match(/<circle /g)).toHaveLength(90);
        expect(overprintMask(null, null)).toBe('none');
    });

    it('escapes what it prints and prints nothing without marks', () => {
        const escaped = mount(TicketCard, { props: { eventMark: "a<b'c" } });
        const print = decodeURIComponent(
            (escaped.element as HTMLElement).style.getPropertyValue(
                '--holo-print',
            ),
        );

        expect(print).toContain('A&lt;B&apos;C');
        expect(print).not.toContain("A<B'C");
    });

    it('gives a revoked ticket no foil', () => {
        const wrapper = mount(TicketCard, { props: { holo: false } });

        expect(wrapper.find('.ticket-holo').exists()).toBe(false);
    });
});

describe('TicketHolderBand, collector number', () => {
    const props = {
        qrSvg: '<svg></svg>',
        doorCode: 'ABCD-1234',
        holderUsername: null,
        role: 'visitor',
        validRange: 'All event days',
        seatLabel: null,
        checkedIn: false,
    };
    const global = { mocks: { $t: (key: string) => key } };

    it('prints the number and lifts the QR box above the sheen', () => {
        const wrapper = mount(TicketHolderBand, {
            props: { ...props, serialLabel: 'SX32 · Nr. 0042' },
            global,
        });

        expect(wrapper.get('[data-test="ticket-serial"]').text()).toBe(
            'SX32 · Nr. 0042',
        );
        expect(wrapper.get('[role="img"]').classes()).toEqual(
            expect.arrayContaining(['relative', 'z-30']),
        );
    });

    it('prints nothing for a ticket without a number', () => {
        const wrapper = mount(TicketHolderBand, { props, global });

        expect(wrapper.find('[data-test="ticket-serial"]').exists()).toBe(
            false,
        );
    });
});
