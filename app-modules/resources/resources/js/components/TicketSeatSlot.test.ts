// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import TicketSeatSlot from './TicketSeatSlot.vue';

/**
 * Resources' seat action on the ticket page (#292 §6.4). On a closed event
 * (D-RES-15, ADR-0092) it offers neither the picker nor "Give up seat": the
 * slot says the event is over.
 */
const global = {
    stubs: { Link: { template: '<a><slot /></a>' } },
    mocks: { $t: (key: string) => key },
};

function seat(overrides: Record<string, unknown> = {}) {
    return {
        admissionId: 'adm-1',
        placeLabel: 'A-2',
        seatingMode: 'pick',
        noFreePlaces: false,
        eventClosed: false,
        pickUrl: null,
        ...overrides,
    };
}

function mountSlot(value: Record<string, unknown> | null) {
    return mount(TicketSeatSlot, {
        props: { seat: value as never },
        global,
    });
}

describe('TicketSeatSlot', () => {
    it('renders nothing without a seat', () => {
        expect(mountSlot(null).text()).toBe('');
    });

    it('offers to change the seat and to give it up while the event is open', () => {
        const wrapper = mountSlot(seat());

        expect(wrapper.text()).toContain('Change seat');
        expect(wrapper.text()).toContain('Give up seat');
        expect(wrapper.find('[data-test="event-closed"]').exists()).toBe(false);
    });

    it('offers a choice to a ticket without a seat while the event is open', () => {
        expect(mountSlot(seat({ placeLabel: null })).text()).toContain(
            'Choose a seat',
        );
    });

    it('says the event is over and offers nothing on a closed event', () => {
        const wrapper = mountSlot(seat({ eventClosed: true }));

        expect(wrapper.get('[data-test="event-closed"]').text()).toBe(
            'This event is over, so its seats can no longer change.',
        );
        expect(wrapper.find('a').exists()).toBe(false);
        expect(wrapper.find('button').exists()).toBe(false);
    });

    it('leads a crew ticket into the registration picker, names the place and has no give-up', () => {
        const wrapper = mountSlot(
            seat({ pickUrl: '/my/registrations/reg-1/seat' }),
        );

        expect(wrapper.get('a').attributes('href')).toBe(
            '/my/registrations/reg-1/seat',
        );
        expect(wrapper.text()).toContain('Change seat');
        expect(wrapper.get('[data-test="crew-seat-place"]').text()).toContain(
            'A-2',
        );
        expect(wrapper.find('button').exists()).toBe(false);
    });

    it('offers a choice to a crew ticket whose seat is not placed yet', () => {
        const wrapper = mountSlot(
            seat({ pickUrl: '/my/registrations/reg-1/seat', placeLabel: null }),
        );

        expect(wrapper.text()).toContain('Choose a seat');
        expect(wrapper.find('[data-test="crew-seat-place"]').exists()).toBe(
            false,
        );
    });
});
