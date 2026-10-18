// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import StatCard from '../admin/StatCard.vue';
import Sparkline from './Sparkline.vue';

const base = {
    title: 'Members',
    valueLabel: 'New members',
    labelHeader: 'Week',
    emptyText: 'No data.',
    tableLabel: 'Show as table',
};

describe('Sparkline', () => {
    it('draws a trend with a summary and a table', () => {
        const wrapper = mount(Sparkline, {
            props: { ...base, values: [1, 3, 4], labels: ['W1', 'W2', 'W3'] },
        });

        const path = wrapper.find('path[stroke="var(--chart-1)"]');
        expect(path.attributes('d')).toMatch(/^M.* L.* L/);
        expect(path.attributes('d')).not.toContain('NaN');
        expect(wrapper.find('svg').attributes('role')).toBe('img');
        expect(wrapper.find('svg').attributes('aria-label')).toBe(
            'Members: 1 → 4',
        );
        expect(wrapper.findAll('tbody tr')).toHaveLength(3);
        expect(wrapper.find('tbody td').text()).toBe('W1');
    });

    it('draws a flat series without NaN and shows the empty text without values', () => {
        const flat = mount(Sparkline, { props: { ...base, values: [2, 2] } });
        expect(flat.find('path').attributes('d')).not.toContain('NaN');

        const empty = mount(Sparkline, { props: { ...base, values: [] } });
        expect(empty.text()).toContain('No data.');
        expect(empty.find('svg').exists()).toBe(false);
    });

    it('sits inside a StatCard through its default slot', () => {
        const wrapper = mount(StatCard, {
            props: { title: 'Members', value: 12 },
            slots: { default: () => [] },
        });
        expect(wrapper.text()).toContain('12');

        const withLine = mount(StatCard, {
            props: { title: 'Members', value: 12 },
            slots: { default: '<span data-test="slotted">trend</span>' },
        });
        expect(withLine.find('[data-test="slotted"]').exists()).toBe(true);
    });
});
