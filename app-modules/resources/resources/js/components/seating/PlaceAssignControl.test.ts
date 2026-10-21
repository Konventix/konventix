// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PlaceAssignControl from './PlaceAssignControl.vue';

/**
 * F3c (D-RES-04): "Give this place to …" in a tapped place's details on the
 * seat assignment's plan. It is offered for a free place, to someone who may
 * place, while somebody waits; it asks for the placement dialog (`assign`)
 * with the person chosen and does nothing else.
 */
const anna = {
    id: 'c1',
    registrantName: 'Anna Beispiel',
    registrationId: 'r1',
    quantity: 2,
};
const ben = {
    id: 'c2',
    registrantName: null,
    registrationId: 'r2',
    quantity: 1,
};

function mountControl(props: Record<string, unknown> = {}) {
    return mount(PlaceAssignControl, {
        props: {
            claims: [anna, ben],
            state: 'free',
            canPlace: true,
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, replace?: Record<string, string>) =>
                    Object.entries(replace ?? {}).reduce(
                        (text, [name, value]) =>
                            text.replace(`:${name}`, value),
                        key,
                    ),
            },
        },
    });
}

describe('PlaceAssignControl', () => {
    it('offers the people who wait, named, and no assignment before one is chosen', () => {
        const wrapper = mountControl();

        expect(wrapper.findAll('option').map((o) => o.text())).toEqual([
            'Choose a person',
            'Anna Beispiel (×2)',
            // Nobody to call by name: the registration stands in.
            'r2 (×1)',
        ]);
        expect(
            wrapper.get('[data-test="assign-here"]').attributes('disabled'),
        ).toBeDefined();
    });

    it('asks for the dialog with the person chosen', async () => {
        const wrapper = mountControl();

        await wrapper.get('select').setValue('c2');
        await wrapper.get('[data-test="assign-here"]').trigger('click');

        expect(wrapper.emitted('assign')).toEqual([['c2']]);
    });

    it('keeps the person chosen for the next place', async () => {
        const wrapper = mountControl({ claimId: 'c1' });

        await wrapper.get('[data-test="assign-here"]').trigger('click');

        expect(wrapper.emitted('assign')).toEqual([['c1']]);
    });

    it('does not make one person choose themselves', async () => {
        const wrapper = mountControl({ claims: [anna] });

        expect(wrapper.find('select').exists()).toBe(false);
        expect(wrapper.text()).toContain('For Anna Beispiel');

        await wrapper.get('[data-test="assign-here"]').trigger('click');

        expect(wrapper.emitted('assign')).toEqual([['c1']]);
    });

    it('offers nothing for a place that is taken, not known yet, or to someone who may not place', () => {
        for (const props of [
            { state: 'booked' },
            { state: 'held' },
            { state: 'unavailable' },
            { state: undefined },
            { canPlace: false },
            { claims: [] },
        ]) {
            expect(
                mountControl(props).find('[data-test="place-assign"]').exists(),
            ).toBe(false);
        }
    });
});
