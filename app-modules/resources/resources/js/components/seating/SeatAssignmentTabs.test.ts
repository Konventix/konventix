// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import SeatAssignmentTabs from './SeatAssignmentTabs.vue';

/**
 * The seat assignment page's tab strip (#614): a tab list with a roving
 * tabindex, the arrow keys, Home and End, and each tab's count.
 */
const tabs = [
    { value: 'claims', label: 'Seat claims', count: 2 },
    { value: 'unpicked', label: 'Row tickets without a seat', count: 4 },
    { value: 'pending', label: 'Open row tickets' },
];

function mountTabs(modelValue = 'claims') {
    return mount(SeatAssignmentTabs, {
        props: { tabs, modelValue },
        attachTo: document.body,
        global: { mocks: { $t: (key: string) => key } },
    });
}

describe('SeatAssignmentTabs', () => {
    it('is a tab list whose selected tab is the only one in the tab order, with its count', () => {
        const wrapper = mountTabs('unpicked');
        const buttons = wrapper.findAll('[role="tab"]');

        expect(wrapper.find('[role="tablist"]').exists()).toBe(true);
        expect(buttons.map((b) => b.attributes('aria-selected'))).toEqual([
            'false',
            'true',
            'false',
        ]);
        expect(buttons.map((b) => b.attributes('tabindex'))).toEqual([
            '-1',
            '0',
            '-1',
        ]);
        expect(buttons[1].text().replace(/\s+/g, ' ')).toBe(
            'Row tickets without a seat (4)',
        );
        expect(buttons[2].text()).toBe('Open row tickets');
        expect(buttons[1].attributes('aria-controls')).toBe(
            'seat-assignment-panel-unpicked',
        );
    });

    it('selects a tab on click', async () => {
        const wrapper = mountTabs();

        await wrapper
            .get('[data-test="seat-assignment-tab-pending"]')
            .trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([['pending']]);
    });

    it('moves with the arrow keys, wrapping, and with Home and End', async () => {
        const wrapper = mountTabs();
        const first = wrapper.get('[data-test="seat-assignment-tab-claims"]');

        await first.trigger('keydown', { key: 'ArrowRight' });
        await first.trigger('keydown', { key: 'ArrowLeft' });
        await first.trigger('keydown', { key: 'End' });
        await wrapper
            .get('[data-test="seat-assignment-tab-pending"]')
            .trigger('keydown', { key: 'Home' });
        await first.trigger('keydown', { key: 'Enter' });

        expect(wrapper.emitted('update:modelValue')).toEqual([
            ['unpicked'],
            ['pending'],
            ['pending'],
            ['claims'],
        ]);
    });
});
