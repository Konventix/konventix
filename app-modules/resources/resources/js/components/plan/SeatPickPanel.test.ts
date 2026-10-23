// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { category, hall } from './__fixtures__/orientationPlan';
import SeatPickPanel from './SeatPickPanel.vue';

/**
 * One plan's panel of the picker. On a closed event (D-RES-15, ADR-0092) it is
 * `readonly`: the scene shows each place as the state map says, and nothing
 * that chooses is left — no Accessibility list, no hints, no save form.
 */
const global = {
    mocks: { $t: (key: string) => key },
    stubs: { SeatPickForm: { template: '<form data-test="pick-form" />' } },
};

function mountPanel(props: Record<string, unknown> = {}) {
    return mount(SeatPickPanel, {
        props: {
            plan: hall,
            categories: [category],
            claim: {
                id: 'claim-1',
                resourceTypeIds: [category.id],
                categoryNames: [category.name],
                seatingMode: 'pick',
                quantity: 1,
                state: 'placed',
                eventName: 'SXLan',
                eventSlug: 'sxlan',
            },
            availability: { a1: 'mine', a2: 'free' },
            selected: ['a1'],
            announcement: '',
            hint: null,
            registrationId: 'reg-1',
            admissionId: null,
            ...props,
        } as never,
        global,
    });
}

describe('SeatPickPanel', () => {
    it('is the picker by default: the Accessibility list, the hints and the save form', () => {
        const wrapper = mountPanel();

        expect(wrapper.text()).toContain('Accessibility');
        expect(wrapper.find('[data-test="pick-form"]').exists()).toBe(true);
    });

    it('is read-only on a closed event: the plan, the own seat marked, nothing to save', () => {
        const wrapper = mountPanel({ readonly: true });

        expect(wrapper.text()).not.toContain('Accessibility');
        expect(wrapper.find('[data-test="pick-form"]').exists()).toBe(false);
        expect(wrapper.find('#plan-list').exists()).toBe(false);
        expect(
            wrapper.get('[data-place-id="a1"]').attributes('data-state'),
        ).toBe('mine');
        expect(wrapper.get('svg').attributes('aria-label')).toBe(
            'The seat plan of the event. Your own seats are marked. Nothing can be changed any more.',
        );
    });

    it('chooses nothing on a tap when read-only', async () => {
        const wrapper = mountPanel({ readonly: true });

        await wrapper.get('[data-place-id="a2"]').trigger('click');

        expect(wrapper.emitted('toggle')).toBeUndefined();
        expect(wrapper.emitted('hint')).toBeUndefined();
    });
});
