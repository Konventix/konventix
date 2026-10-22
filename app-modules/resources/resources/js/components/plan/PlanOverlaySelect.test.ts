// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import PlanOverlaySelect from './PlanOverlaySelect.vue';

/**
 * F3d (D-RES-05): the toggle for what the seats say — nothing, the name, the
 * team, the competition status — as a labelled native select that reports
 * the choice to the view's state and nothing else.
 */
function mountSelect(modelValue = 'none') {
    return mount(PlanOverlaySelect, {
        props: { modelValue: modelValue as 'none' },
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('PlanOverlaySelect', () => {
    it('offers the four overlays in order, labelled', () => {
        const wrapper = mountSelect();
        const select = wrapper.get('select');

        expect(
            wrapper
                .findAll('option')
                .map((o) => `${o.attributes('value')}|${o.text()}`),
        ).toEqual([
            'none|Nothing',
            'name|Name',
            'team|Team',
            'status|Tournament status',
        ]);
        expect(wrapper.get('label').text()).toBe('Show on seats');
        expect(wrapper.get('label').attributes('for')).toBe(
            select.attributes('id'),
        );
    });

    it('shows the overlay it was given', () => {
        expect(
            (mountSelect('team').get('select').element as HTMLSelectElement)
                .value,
        ).toBe('team');
    });

    it('reports a choice', async () => {
        const wrapper = mountSelect();

        await wrapper.get('select').setValue('status');

        expect(wrapper.emitted('update:modelValue')).toEqual([['status']]);
    });
});
